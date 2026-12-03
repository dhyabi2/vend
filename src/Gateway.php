<?php
/**
 * Part of omnipay-nano.
 *
 * @package OmnipayNano
 * @license MIT
 */

namespace Omnipay\Nano;

use Omnipay\Common\AbstractGateway;
use Omnipay\Nano\Core\ClaimStore;
use Omnipay\Nano\Message\CompletePurchaseRequest;
use Omnipay\Nano\Message\PurchaseRequest;

/**
 * Nano (XNO) gateway: the buyer sends XNO straight to the merchant's own account; completePurchase checks the
 * send block against a node the merchant chooses. No processor account, no API key, no seed or private key.
 *
 *   $gateway = Omnipay::create('Nano');
 *   $gateway->initialize([
 *       'payTo'      => 'nano_...',              // the merchant's own account
 *       'nodeUrl'    => 'https://node.example',  // any Nano node RPC (https, or http to localhost)
 *       'rate'       => '0.8',                   // XNO for one unit of the order currency
 *       'claimStore' => new PdoClaimStore($pdo), // durable: a block pays one order, once
 *   ]);
 */
class Gateway extends AbstractGateway
{
    public function getName()
    {
        return 'Nano';
    }

    public function getDefaultParameters()
    {
        return array(
            'payTo' => '',
            'nodeUrl' => '',
            'rate' => '',
        );
    }

    public function getPayTo()
    {
        return $this->getParameter('payTo');
    }

    public function setPayTo($value)
    {
        return $this->setParameter('payTo', $value);
    }

    public function getNodeUrl()
    {
        return $this->getParameter('nodeUrl');
    }

    public function setNodeUrl($value)
    {
        return $this->setParameter('nodeUrl', $value);
    }

    public function getRate()
    {
        return $this->getParameter('rate');
    }

    public function setRate($value)
    {
        return $this->setParameter('rate', $value);
    }

    /**
     * @return ClaimStore|null
     */
    public function getClaimStore()
    {
        return $this->getParameter('claimStore');
    }

    public function setClaimStore(ClaimStore $value)
    {
        return $this->setParameter('claimStore', $value);
    }

    /**
     * Quote an order: amount, currency and transactionId in; the account, raw amount and binding out.
     *
     * @return PurchaseRequest
     */
    public function purchase(array $options = array())
    {
        return $this->createRequest(PurchaseRequest::class, $options);
    }

    /**
     * Settle an order: transactionId, the stored quote and the buyer's block hash (transactionReference) in.
     *
     * @return CompletePurchaseRequest
     */
    public function completePurchase(array $options = array())
    {
        return $this->createRequest(CompletePurchaseRequest::class, $options);
    }
}
