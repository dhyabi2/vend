from __future__ import annotations

from payments.models import BasePayment


class Payment(BasePayment):
    def get_failure_url(self) -> str:
        return "http://cancel.com"

    def get_success_url(self) -> str:
        return "http://success.com"
