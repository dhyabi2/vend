from __future__ import annotations

from django.db import models


class NanoBlockClaim(models.Model):
    """One Nano send block, claimed by the one payment it settled.

    The block hash is the primary key, so the database refuses a second claim
    for the same block whatever process or server asks.
    """

    block_hash = models.CharField(max_length=64, primary_key=True)
    payment_token = models.CharField(max_length=36)
    created = models.DateTimeField(auto_now_add=True)

    class Meta:
        verbose_name = "Nano block claim"

    def __str__(self) -> str:
        return self.block_hash
