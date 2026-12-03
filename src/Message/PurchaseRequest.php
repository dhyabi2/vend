<?php
/**
 * Part of omnipay-nano.
 *
 * @package OmnipayNano
 * @license MIT
 */

namespace Omnipay\Nano\Message;

use Omnipay\Common\Exception\InvalidRequestException;
use Omnipay\Common\Message\AbstractRequest;
use Omnipay\Nano\Core\Binding;

/**
 * Quotes one order. No network call: the amount in raw is derived from the order amount and the rate with
 * integer arithmetic, and the binding representative from the transactionId, account and raw amount.
 */
class PurchaseRequest extends AbstractRequest
{
    public function getPayTo()
    {
        return $this->getParameter('payTo');
    }

    public function setPayTo($value)
    {
        return $this->setParameter('payTo', $value);
    }

    public function getRate()
    {
        return $this->getParameter('rate');
    }

    public function setRate($value)
    {
        return $this->setParameter('rate', $value);
    }

    // Accepted so that the gateway's parameters pass through createRequest(); unused when quoting.
    public function setNodeUrl($value)
    {
        return $this->setParameter('nodeUrl', $value);
    }

    public function setClaimStore($value)
    {
        return $this->setParameter('claimStore', $value);
    }

    public function getData()
    {
        $this->validate('payTo', 'rate', 'amount', 'currency', 'transactionId');

        try {
            $order_key = Binding::order_key((string) $this->getTransactionId());
            $quote = Binding::quote((string) $this->getAmount(), (string) $this->getRate(), (string) $this->getPayTo(), $order_key);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidRequestException($e->getMessage());
        }

        return array(
            'transactionId' => (string) $this->getTransactionId(),
            'quote' => $quote,
            'uri' => Binding::uri($quote),
        );
    }

    public function sendData($data)
    {
        return $this->response = new PurchaseResponse($this, $data);
    }
}
