from __future__ import annotations

from django.db import migrations
from django.db import models


class Migration(migrations.Migration):
    initial = True

    dependencies: list = []

    operations = [
        migrations.CreateModel(
            name="NanoBlockClaim",
            fields=[
                (
                    "block_hash",
                    models.CharField(max_length=64, primary_key=True, serialize=False),
                ),
                ("payment_token", models.CharField(max_length=36)),
                ("created", models.DateTimeField(auto_now_add=True)),
            ],
            options={"verbose_name": "Nano block claim"},
        ),
    ]
