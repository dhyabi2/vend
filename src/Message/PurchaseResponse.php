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
 * A quote, not a payment: the order is pending until completePurchase settles a block for it. Store getQuote()
 * with the order and show the buyer the account, the amount and the representative (or getPaymentUri()).
 */
class PurchaseResponse extends AbstractResponse
{
    public function isSuccessful()
    {
        return false;
    }

    public function isPending()
    {
        return true;
    }

    public function getTransactionId()
    {
        return $this->data['transactionId'];
    }

    /**
     * @return array{pay_to:string,raw:string,xno:string,representative:string}
     */
    public function getQuote()
    {
        return $this->data['quote'];
    }

    public function getPaymentUri()
    {
        return $this->data['uri'];
    }
}
