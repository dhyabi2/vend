from __future__ import annotations

SECRET_KEY = "NOTREALLY"
PAYMENT_HOST = "example.com"
PAYMENT_MODEL = "shop.Payment"
USE_TZ = True
DEFAULT_AUTO_FIELD = "django.db.models.AutoField"

INSTALLED_APPS = [
    "django.contrib.contenttypes",
    "django.contrib.sites",
    "payments",
    "payments_nano",
    "tests.shop",
]

ROOT_URLCONF = "tests.urls"

DATABASES = {
    "default": {
        "ENGINE": "django.db.backends.sqlite3",
        "NAME": ":memory:",
    }
}

PAYMENT_VARIANTS = {
    "nano": (
        "payments_nano.NanoProvider",
        {
            "account": "nano_1111111111111111111111111111111111111111111111111111hifc8npp",
            "node_url": "https://node.example/rpc",
        },
    ),
}
