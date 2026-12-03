from __future__ import annotations

from django.apps import AppConfig


class PaymentsNanoConfig(AppConfig):
    name = "payments_nano"
    verbose_name = "Nano payments"
    default_auto_field = "django.db.models.AutoField"
