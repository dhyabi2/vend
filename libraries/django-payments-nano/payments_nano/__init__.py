"""A django-payments provider for Nano (XNO).

Add ``"payments_nano"`` to ``INSTALLED_APPS`` (it holds one table, the block
claims), run ``migrate``, and add a variant::

    PAYMENT_VARIANTS = {
        "nano": (
            "payments_nano.NanoProvider",
            {"account": "nano_...", "node_url": "https://your-node.example/rpc"},
        ),
    }
"""

from __future__ import annotations

import logging
from urllib.error import URLError

from django.core.exceptions import ImproperlyConfigured
from django.db import IntegrityError
from django.db import transaction
from django.http import HttpResponseRedirect
from django.utils import timezone

from payments import PaymentStatus
from payments.core import BasicProvider
from payments.signals import status_changed

from . import binding
from .forms import NanoPaymentForm

__all__ = ["NanoProvider"]

logger = logging.getLogger("payments_nano")


class NanoProvider(BasicProvider):
    """Payment provider for Nano (XNO).

    The customer's wallet sends the exact amount straight to ``account``; this
    backend never holds a key or a seed and never sends funds. Each payment gets
    a random order id, and the customer's send block must set its
    ``representative`` to an account derived from that order id, the
    destination and the exact amount, so one block can only pay one order. The
    customer then submits the block hash, which is read from the node at
    ``node_url``. A matching hash is claimed in the ``payments_nano`` table,
    whose primary key is the hash, before the payment is confirmed: the
    database refuses a second claim from any payment, also after a restart and
    also when two payments submit the same hash at the same moment.

    Payments must use the currency ``XNO``; the amount in raw is derived from
    ``payment.total`` (1 XNO = 10**30 raw).

    This backend does not support pre-authorization, refunds or fraud detection.

    :param account: The ``nano_`` account that receives payments. Its checksum is
        verified.
    :param node_url: URL of a Nano node RPC endpoint you trust (https, or http on
        a loopback address).
    :param timeout: Seconds to wait for the node.
    """

    def __init__(self, account, node_url, timeout=10.0, **kwargs) -> None:
        super().__init__(**kwargs)
        if not self._capture:
            raise ImproperlyConfigured("Nano does not support pre-authorization.")
        try:
            self.account = binding.normalize_account(account)
            self.node_url = binding.check_node_url(node_url)
        except ValueError as e:
            raise ImproperlyConfigured(str(e)) from e
        self.timeout = timeout

    def get_price_raw(self, payment) -> int:
        if payment.currency != "XNO":
            raise ImproperlyConfigured(
                f"Nano payments must use the currency XNO, not {payment.currency}."
            )
        return binding.xno_to_raw(payment.total)

    def get_order_id(self, payment) -> str:
        """Return the payment's order id.

        It is the payment's ``token`` (a random UUID that django-payments
        assigns once, on the first save, and never changes) without dashes, so
        showing the payment page writes nothing: two page loads at the same
        moment show the same id, and no later save can replace the id a
        customer already paid for. An id stored in ``attrs.nano_order_id`` by
        an earlier version of this package is kept.
        """
        order_id = getattr(payment.attrs, "nano_order_id", None)
        if order_id:
            return order_id
        if not payment.token:
            payment.save()  # BasePayment.save assigns the token
        return payment.token.replace("-", "")

    def get_nano_request(self, payment) -> dict:
        """What the customer's wallet must send for this payment."""
        price_raw = self.get_price_raw(payment)
        order_id = self.get_order_id(payment)
        return {
            "pay_to": self.account,
            "amount_raw": str(price_raw),
            "representative": binding.commitment_representative(
                order_id, self.account, price_raw
            ),
        }

    def get_form(self, payment, data=None):
        nano_request = self.get_nano_request(payment)
        if payment.status == PaymentStatus.WAITING:
            self._move_status(
                payment,
                [PaymentStatus.WAITING],
                {"status": PaymentStatus.INPUT, "message": ""},
            )
        return NanoPaymentForm(
            data=data,
            action=self.get_return_url(payment),
            method="post",
            provider=self,
            payment=payment,
            hidden_inputs=False,
            nano_request=nano_request,
        )

    def is_block_used(self, payment, block_hash: str) -> bool:
        """Whether another payment already holds this block hash.

        A cheap check before the node is asked; :meth:`claim_block` is the one
        that holds under concurrency.
        """
        return (
            type(payment)
            ._default_manager.filter(transaction_id=block_hash)
            .exclude(pk=payment.pk)
            .exists()
        )

    def claim_block(self, payment, block_hash: str) -> bool:
        """Claim ``block_hash`` for ``payment``; False if another payment has it.

        The claim row's primary key is the hash, so the database itself lets
        one payment win. Claiming the same hash again for the same payment is
        allowed (a re-submitted form).
        """
        from .models import NanoBlockClaim

        token = str(payment.token)
        try:
            with transaction.atomic():
                claim, _created = NanoBlockClaim.objects.get_or_create(
                    block_hash=block_hash, defaults={"payment_token": token}
                )
        except IntegrityError:
            return False
        return claim.payment_token == token

    def verify(self, payment, block_hash: str) -> str:
        price_raw = self.get_price_raw(payment)
        order_id = self.get_order_id(payment)
        try:
            block_info = binding.fetch_block_info(
                self.node_url, block_hash, timeout=self.timeout
            )
        except (URLError, OSError, ValueError):
            return binding.INCONCLUSIVE
        return binding.check_block(
            block_info, pay_to=self.account, price_raw=price_raw, order_id=order_id
        )

    # Only a payment still waiting for its money can be confirmed. A payment
    # the shop has refunded, rejected or marked as an error stays so, even when
    # its own block hash is submitted again.
    PAYABLE = (PaymentStatus.WAITING, PaymentStatus.INPUT)

    def _move_status(self, payment, from_statuses, fields) -> bool:
        """Write ``fields`` only if the row's status is still one of
        ``from_statuses``; send ``status_changed`` only when the row changed.

        The check is made by the database in the UPDATE itself, so a copy of
        the payment loaded before another request changed it cannot write an
        old status back.
        """
        model = type(payment)
        changed = (
            model._default_manager.filter(
                pk=payment.pk, status__in=list(from_statuses)
            ).update(modified=timezone.now(), **fields)
        )
        if changed:
            for name, value in fields.items():
                setattr(payment, name, value)
            status_changed.send(sender=model, instance=payment)
        return bool(changed)

    def process_data(self, payment, request):
        if payment.status == PaymentStatus.CONFIRMED:
            return HttpResponseRedirect(payment.get_success_url())
        if payment.status not in self.PAYABLE:
            return HttpResponseRedirect(payment.get_failure_url())
        form = NanoPaymentForm(data=request.POST, hidden_inputs=False)
        if not form.is_valid():
            return HttpResponseRedirect(payment.get_failure_url())
        block_hash = form.cleaned_data["block_hash"]
        if self.is_block_used(payment, block_hash):
            return HttpResponseRedirect(payment.get_failure_url())
        if self.verify(payment, block_hash) != binding.MATCHED:
            return HttpResponseRedirect(payment.get_failure_url())
        # Claimed only after the block matched this order, so nobody can block
        # a customer's hash by submitting it to a payment of their own first.
        if not self.claim_block(payment, block_hash):
            return HttpResponseRedirect(payment.get_failure_url())
        # Several submissions of the same block for the same payment may all get
        # here; the conditional UPDATE lets exactly one of them move the
        # payment from WAITING or INPUT to CONFIRMED and send status_changed.
        fields = {
            "status": PaymentStatus.CONFIRMED,
            "message": "",
            "transaction_id": block_hash,
            "captured_amount": payment.total,
        }
        if self._move_status(payment, self.PAYABLE, fields):
            return HttpResponseRedirect(payment.get_success_url())
        # Another request changed the row first: success only if it confirmed
        # this payment with this block, never for a payment that was refunded
        # in between.
        model = type(payment)
        current = (
            model._default_manager.filter(pk=payment.pk)
            .values_list("status", "transaction_id")
            .first()
        )
        confirmed = bool(current) and current[0] == PaymentStatus.CONFIRMED
        if current and current[1] == block_hash:
            # The row already names this block (confirmed by it, perhaps
            # refunded since): nothing is missing from the shop's records.
            if confirmed:
                return HttpResponseRedirect(payment.get_success_url())
            return HttpResponseRedirect(payment.get_failure_url())
        # The block matched this order and is claimed by it, so its funds are
        # at the shop's account, but the payment row does not name it: a second
        # payment for an order already confirmed by another block, or a block
        # for an order closed in between. Say so where the shop can see it.
        logger.warning(
            "Nano block %s matched payment %s and is claimed by it, but the "
            "payment is %s with transaction %s; the funds of this block are "
            "not recorded on the payment",
            block_hash,
            payment.token,
            current[0] if current else None,
            current[1] if current else None,
        )
        if confirmed:
            return HttpResponseRedirect(payment.get_success_url())
        return HttpResponseRedirect(payment.get_failure_url())
