"""The provider driven through django-payments' own process view and models."""

from __future__ import annotations

from decimal import Decimal
from unittest.mock import patch

import pytest
from django.db import IntegrityError

from payments import PaymentStatus
from payments.core import provider_factory
from payments.core import PROVIDER_CACHE
from payments.signals import status_changed
from payments_nano import NanoProvider
from payments_nano.binding import XNO_RAW
from payments_nano.binding import commitment_representative
from payments_nano.models import NanoBlockClaim
from tests.shop.models import Payment

ACCOUNT = "nano_1111111111111111111111111111111111111111111111111111hifc8npp"
NODE_URL = "https://node.example/rpc"
BLOCK_HASH = "C" * 64
FETCH = "payments_nano.binding.fetch_block_info"

pytestmark = pytest.mark.django_db


def new_payment(total: str = "0.05") -> Payment:
    return Payment.objects.create(variant="nano", currency="XNO", total=Decimal(total))


def fresh_provider() -> NanoProvider:
    """A provider built from settings, as after a process restart."""
    return NanoProvider(account=ACCOUNT, node_url=NODE_URL)


def block_for(payment: Payment) -> dict:
    provider = fresh_provider()
    price_raw = provider.get_price_raw(payment)
    return {
        "subtype": "send",
        "confirmed": "true",
        "amount": str(price_raw),
        "contents": {
            "link_as_account": ACCOUNT,
            "representative": commitment_representative(
                provider.get_order_id(payment), ACCOUNT, price_raw
            ),
        },
    }


def submit(client, payment: Payment, block_hash: str = BLOCK_HASH):
    return client.post(
        f"/payments/process/{payment.token}/", {"block_hash": block_hash}
    )


def test_variant_loads_from_settings() -> None:
    payment = new_payment()
    provider = provider_factory("nano", payment)
    assert isinstance(provider, NanoProvider)
    assert provider.account == ACCOUNT


def test_price_is_derived_from_total() -> None:
    assert fresh_provider().get_price_raw(new_payment("0.05")) == 5 * XNO_RAW // 100
    assert fresh_provider().get_price_raw(new_payment("12")) == 12 * XNO_RAW


def test_process_view_confirms_and_claims(client) -> None:
    payment = new_payment()
    info = block_for(payment)
    seen = []

    def on_change(sender, instance, **kwargs):
        seen.append(instance.status)

    status_changed.connect(on_change)
    try:
        with patch(FETCH, return_value=info):
            response = submit(client, payment)
    finally:
        status_changed.disconnect(on_change)
    assert response["Location"] == "http://success.com"
    payment.refresh_from_db()
    assert payment.status == PaymentStatus.CONFIRMED
    assert payment.transaction_id == BLOCK_HASH
    assert payment.captured_amount == Decimal("0.05")
    assert seen == [PaymentStatus.CONFIRMED]
    claim = NanoBlockClaim.objects.get(block_hash=BLOCK_HASH)
    assert claim.payment_token == payment.token


def test_order_id_survives_reload() -> None:
    payment = new_payment()
    first = fresh_provider().get_nano_request(payment)
    reloaded = Payment.objects.get(pk=payment.pk)
    assert fresh_provider().get_nano_request(reloaded) == first


def test_claim_held_by_another_payment_refused(client) -> None:
    # The other payment claimed the hash but has not stored transaction_id yet:
    # the moment two submissions race. The cheap transaction_id check passes,
    # the claim table does not.
    other = new_payment()
    NanoBlockClaim.objects.create(block_hash=BLOCK_HASH, payment_token=other.token)
    payment = new_payment()
    with patch(FETCH, return_value=block_for(payment)) as fetch:
        response = submit(client, payment)
    fetch.assert_called_once()
    assert response["Location"] == "http://cancel.com"
    payment.refresh_from_db()
    assert payment.status != PaymentStatus.CONFIRMED
    assert payment.transaction_id == ""
    assert NanoBlockClaim.objects.get(block_hash=BLOCK_HASH).payment_token == other.token


def test_one_block_pays_once_across_restarts(client) -> None:
    first = new_payment()
    with patch(FETCH, return_value=block_for(first)):
        submit(client, first)
    # Process restart: provider instances are rebuilt from settings.
    PROVIDER_CACHE.clear()
    second = new_payment()
    with patch(FETCH, return_value=block_for(first)) as fetch:
        response = submit(client, second)
    fetch.assert_not_called()  # refused by the stored transaction_id first
    assert response["Location"] == "http://cancel.com"
    second.refresh_from_db()
    assert second.status != PaymentStatus.CONFIRMED
    assert NanoBlockClaim.objects.count() == 1


def test_claim_is_idempotent_for_its_own_payment() -> None:
    payment = new_payment()
    assert fresh_provider().claim_block(payment, BLOCK_HASH)
    assert fresh_provider().claim_block(payment, BLOCK_HASH)
    assert not fresh_provider().claim_block(new_payment(), BLOCK_HASH)
    assert NanoBlockClaim.objects.count() == 1


def test_claim_refused_when_database_refuses() -> None:
    payment = new_payment()
    with patch.object(
        NanoBlockClaim.objects, "get_or_create", side_effect=IntegrityError("dup")
    ):
        assert not fresh_provider().claim_block(payment, BLOCK_HASH)


def test_unmatched_block_claims_nothing(client) -> None:
    payment = new_payment()
    info = block_for(payment)
    info["amount"] = str(int(info["amount"]) - 1)
    with patch(FETCH, return_value=info):
        response = submit(client, payment)
    assert response["Location"] == "http://cancel.com"
    assert not NanoBlockClaim.objects.exists()


def test_confirmed_payment_is_not_read_again(client) -> None:
    payment = new_payment()
    with patch(FETCH, return_value=block_for(payment)):
        submit(client, payment)
    with patch(FETCH) as fetch:
        response = submit(client, payment)
    fetch.assert_not_called()
    assert response["Location"] == "http://success.com"


def test_page_load_writes_nothing() -> None:
    # Two requests that loaded the same fresh payment before either showed the
    # page: neither saves, and both show the same order id.
    payment = new_payment()
    first = Payment.objects.get(pk=payment.pk)
    second = Payment.objects.get(pk=payment.pk)
    with patch.object(Payment, "save", side_effect=AssertionError("saved")):
        shown_first = fresh_provider().get_nano_request(first)
        shown_second = fresh_provider().get_nano_request(second)
    assert shown_first == shown_second
    assert fresh_provider().get_order_id(first) == payment.token.replace("-", "")
    assert len(fresh_provider().get_order_id(first)) == 32


def test_order_id_stored_by_earlier_version_is_kept() -> None:
    payment = new_payment()
    payment.attrs.nano_order_id = "ab" * 16
    payment.save()
    reloaded = Payment.objects.get(pk=payment.pk)
    assert fresh_provider().get_order_id(reloaded) == "ab" * 16


def test_same_block_submitted_twice_at_once_confirms_once(rf) -> None:
    # Both requests loaded the payment before either confirmed it, so both
    # pass the status check, match the block and hold the same claim.
    payment = new_payment()
    info = block_for(payment)
    first = Payment.objects.get(pk=payment.pk)
    second = Payment.objects.get(pk=payment.pk)
    seen = []

    def on_change(sender, instance, **kwargs):
        seen.append(instance.status)

    status_changed.connect(on_change)
    try:
        with patch(FETCH, return_value=info):
            for loaded in (first, second):
                request = rf.post("/x", {"block_hash": BLOCK_HASH})
                response = fresh_provider().process_data(loaded, request)
                assert response["Location"] == "http://success.com"
    finally:
        status_changed.disconnect(on_change)
    assert seen == [PaymentStatus.CONFIRMED]
    payment.refresh_from_db()
    assert payment.status == PaymentStatus.CONFIRMED
    assert payment.transaction_id == BLOCK_HASH
    assert payment.captured_amount == Decimal("0.05")


def record_signals():
    seen = []

    def on_change(sender, instance, **kwargs):
        seen.append(instance.status)

    status_changed.connect(on_change, weak=False)
    return seen, on_change


@pytest.mark.parametrize(
    "closed", [PaymentStatus.REFUNDED, PaymentStatus.REJECTED, PaymentStatus.ERROR]
)
def test_closed_payment_is_not_confirmed_by_its_own_block(client, closed) -> None:
    # The shop confirmed the payment, then refunded (or rejected) it. The
    # customer posts the same block hash again: it must stay closed.
    payment = new_payment()
    info = block_for(payment)
    with patch(FETCH, return_value=info):
        submit(client, payment)
    payment.refresh_from_db()
    payment.change_status(closed)
    seen, on_change = record_signals()
    try:
        with patch(FETCH, return_value=info) as fetch:
            response = submit(client, payment)
    finally:
        status_changed.disconnect(on_change)
    fetch.assert_not_called()
    assert response["Location"] == "http://cancel.com"
    assert seen == []
    payment.refresh_from_db()
    assert payment.status == closed


def test_stale_copy_cannot_confirm_a_refunded_payment(rf) -> None:
    # A request loaded the payment while it was still waiting; before it got
    # to the database, the payment was confirmed and then refunded. Its copy
    # still says WAITING, so only the database can refuse it.
    payment = new_payment()
    info = block_for(payment)
    stale = Payment.objects.get(pk=payment.pk)
    with patch(FETCH, return_value=info):
        fresh_provider().process_data(
            Payment.objects.get(pk=payment.pk),
            rf.post("/x", {"block_hash": BLOCK_HASH}),
        )
    Payment.objects.get(pk=payment.pk).change_status(PaymentStatus.REFUNDED)
    seen, on_change = record_signals()
    try:
        with patch(FETCH, return_value=info):
            response = fresh_provider().process_data(
                stale, rf.post("/x", {"block_hash": BLOCK_HASH})
            )
    finally:
        status_changed.disconnect(on_change)
    assert response["Location"] == "http://cancel.com"
    assert seen == []
    payment.refresh_from_db()
    assert payment.status == PaymentStatus.REFUNDED


def test_stale_page_load_does_not_reopen_a_confirmed_payment(client) -> None:
    # A payment page loaded the row at WAITING; another request confirmed the
    # payment before this page built its form.
    payment = new_payment()
    stale = Payment.objects.get(pk=payment.pk)
    with patch(FETCH, return_value=block_for(payment)):
        submit(client, payment)
    seen, on_change = record_signals()
    try:
        fresh_provider().get_form(stale)
    finally:
        status_changed.disconnect(on_change)
    assert seen == []
    payment.refresh_from_db()
    assert payment.status == PaymentStatus.CONFIRMED


def test_page_load_moves_waiting_to_input_once() -> None:
    payment = new_payment()
    first = Payment.objects.get(pk=payment.pk)
    second = Payment.objects.get(pk=payment.pk)
    seen, on_change = record_signals()
    try:
        fresh_provider().get_form(first)
        fresh_provider().get_form(second)
    finally:
        status_changed.disconnect(on_change)
    assert seen == [PaymentStatus.INPUT]
    assert first.status == PaymentStatus.INPUT
    payment.refresh_from_db()
    assert payment.status == PaymentStatus.INPUT


def test_page_load_clears_the_message_as_change_status_did() -> None:
    payment = new_payment()
    Payment.objects.filter(pk=payment.pk).update(message="earlier note")
    payment.refresh_from_db()
    fresh_provider().get_form(payment)
    payment.refresh_from_db()
    assert payment.status == PaymentStatus.INPUT
    assert payment.message == ""


def test_second_block_for_a_confirmed_order_is_logged(rf, caplog) -> None:
    # A customer paid twice with two different blocks. The first confirmed the
    # payment; the second arrives on a copy loaded before that. Its funds are
    # at the shop, so the shop must be able to see it.
    payment = new_payment()
    info = block_for(payment)
    stale = Payment.objects.get(pk=payment.pk)
    with patch(FETCH, return_value=info):
        fresh_provider().process_data(
            Payment.objects.get(pk=payment.pk),
            rf.post("/x", {"block_hash": BLOCK_HASH}),
        )
    second = "D" * 64
    seen, on_change = record_signals()
    try:
        with caplog.at_level("WARNING", logger="payments_nano"):
            with patch(FETCH, return_value=info):
                response = fresh_provider().process_data(
                    stale, rf.post("/x", {"block_hash": second})
                )
    finally:
        status_changed.disconnect(on_change)
    assert response["Location"] == "http://success.com"
    assert seen == []
    payment.refresh_from_db()
    assert payment.transaction_id == BLOCK_HASH
    assert NanoBlockClaim.objects.get(pk=second).payment_token == str(payment.token)
    assert [r.levelname for r in caplog.records] == ["WARNING"]
    assert second in caplog.records[0].getMessage()
    assert BLOCK_HASH in caplog.records[0].getMessage()


def test_same_block_resubmitted_is_not_logged(rf, caplog) -> None:
    payment = new_payment()
    info = block_for(payment)
    stale = Payment.objects.get(pk=payment.pk)
    with patch(FETCH, return_value=info):
        fresh_provider().process_data(
            Payment.objects.get(pk=payment.pk),
            rf.post("/x", {"block_hash": BLOCK_HASH}),
        )
    with caplog.at_level("WARNING", logger="payments_nano"):
        with patch(FETCH, return_value=info):
            response = fresh_provider().process_data(
                stale, rf.post("/x", {"block_hash": BLOCK_HASH})
            )
    assert response["Location"] == "http://success.com"
    assert caplog.records == []


def test_block_for_an_order_refunded_in_between_is_logged(rf, caplog) -> None:
    payment = new_payment()
    info = block_for(payment)
    stale = Payment.objects.get(pk=payment.pk)
    Payment.objects.get(pk=payment.pk).change_status(PaymentStatus.REFUNDED)
    with caplog.at_level("WARNING", logger="payments_nano"):
        with patch(FETCH, return_value=info):
            response = fresh_provider().process_data(
                stale, rf.post("/x", {"block_hash": BLOCK_HASH})
            )
    assert response["Location"] == "http://cancel.com"
    payment.refresh_from_db()
    assert payment.status == PaymentStatus.REFUNDED
    assert len(caplog.records) == 1
    assert BLOCK_HASH in caplog.records[0].getMessage()


def test_refund_after_confirm_by_the_same_block_is_not_logged(rf, caplog) -> None:
    # The row already names this block, so nothing is missing from the shop's
    # records: refused, and no warning.
    payment = new_payment()
    info = block_for(payment)
    stale = Payment.objects.get(pk=payment.pk)
    with patch(FETCH, return_value=info):
        fresh_provider().process_data(
            Payment.objects.get(pk=payment.pk),
            rf.post("/x", {"block_hash": BLOCK_HASH}),
        )
    Payment.objects.get(pk=payment.pk).change_status(PaymentStatus.REFUNDED)
    with caplog.at_level("WARNING", logger="payments_nano"):
        with patch(FETCH, return_value=info):
            response = fresh_provider().process_data(
                stale, rf.post("/x", {"block_hash": BLOCK_HASH})
            )
    assert response["Location"] == "http://cancel.com"
    assert caplog.records == []
