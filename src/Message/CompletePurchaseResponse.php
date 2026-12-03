<?php
/**
 * Part of omnipay-nano.
 *
 * @package OmnipayNano
 * @license MIT
 */

namespace Omnipay\Nano\Message;

use Omnipay\Common\Message\AbstractResponse;

/**
 * The outcome of one settle. getCode(): 'paid', 'repeat' or 'refused'; getMessage(): the refusal reason
 * (bad_hash, bad_quote, used, order_paid, no_block, unconfirmed, not_send, bad_amount, wrong_account, underpaid,
 * not_bound) or 'in_progress' for a repeat whose paid answer was not yet marked settled.
 *
 * Fulfil the order only when isSuccessful(), then call markSettled(). A 'repeat' is never a second payment: when
 * isFulfilled() is false on a repeat, finish only from your own record of the order (unfulfilled, and no request
 * for it in flight), never by treating the repeat as paid.
 */
class CompletePurchaseResponse extends AbstractResponse
{
    public function isSuccessful()
    {
        return 'paid' === $this->data['status'];
    }

    public function isRepeat()
    {
        return 'repeat' === $this->data['status'];
    }

    /**
     * On a repeat: whether markSettled() was reached for this block.
     */
    public function isFulfilled()
    {
        return !empty($this->data['fulfilled']);
    }

    public function getCode()
    {
        return $this->data['status'];
    }

    public function getMessage()
    {
        return '' === $this->data['reason'] ? null : $this->data['reason'];
    }

    public function getTransactionId()
    {
        return $this->data['transactionId'];
    }

    public function getTransactionReference()
    {
        return '' === $this->data['hash'] ? null : $this->data['hash'];
    }

    /**
     * Record that the order was fulfilled with this block, after the application saved it.
     */
    public function markSettled()
    {
        if (!$this->isSuccessful()) {
            throw new \LogicException('Only a paid settle can be marked settled.');
        }
        $this->getRequest()->getClaimStore()->mark_done($this->data['hash']);
    }
}
