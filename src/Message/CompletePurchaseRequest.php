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
use Omnipay\Nano\Core\ClaimStore;
use Omnipay\Nano\Core\Settlement;
use Omnipay\Nano\Core\Verifier;

/**
 * Settles one order with the buyer's send block hash (transactionReference): reads block_info from the
 * merchant's node, checks confirmed / send / account / amount / binding, then claims the hash in the ClaimStore.
 */
class CompletePurchaseRequest extends AbstractRequest
{
    public function getNodeUrl()
    {
        return $this->getParameter('nodeUrl');
    }

    public function setNodeUrl($value)
    {
        return $this->setParameter('nodeUrl', $value);
    }

    /**
     * @return ClaimStore|null
     */
    public function getClaimStore()
    {
        return $this->getParameter('claimStore');
    }

    public function setClaimStore($value)
    {
        return $this->setParameter('claimStore', $value);
    }

    /**
     * The quote stored with the order at purchase (PurchaseResponse::getQuote()).
     */
    public function getQuote()
    {
        return $this->getParameter('quote');
    }

    public function setQuote($value)
    {
        return $this->setParameter('quote', $value);
    }

    // Accepted so that the gateway's parameters pass through createRequest(); the stored quote decides.
    public function setPayTo($value)
    {
        return $this->setParameter('payTo', $value);
    }

    public function setRate($value)
    {
        return $this->setParameter('rate', $value);
    }

    public function getData()
    {
        $this->validate('transactionId', 'transactionReference', 'quote', 'nodeUrl', 'claimStore');
        if (!$this->getClaimStore() instanceof ClaimStore) {
            throw new InvalidRequestException('claimStore must be a ClaimStore: a replay is refused only by a durable claim.');
        }
        if (!Binding::is_node_url((string) $this->getNodeUrl())) {
            throw new InvalidRequestException('nodeUrl must be https, or http to localhost.');
        }
        if (!is_array($this->getQuote())) {
            throw new InvalidRequestException('quote must be the array stored at purchase.');
        }
        try {
            $order_key = Binding::order_key((string) $this->getTransactionId());
        } catch (\InvalidArgumentException $e) {
            throw new InvalidRequestException($e->getMessage());
        }

        return array(
            'transactionId' => (string) $this->getTransactionId(),
            'orderKey' => $order_key,
            'quote' => $this->getQuote(),
            'hash' => (string) $this->getTransactionReference(),
        );
    }

    public function sendData($data)
    {
        $settlement = new Settlement($this->getClaimStore(), function ($hash) {
            return $this->readBlock($hash);
        });
        $result = $settlement->settle($data['orderKey'], $data['quote'], $data['hash']);

        return $this->response = new CompletePurchaseResponse($this, $result + array('transactionId' => $data['transactionId']));
    }

    /**
     * block_info (json_block) from the merchant's node; null for an error, a non-200 reply or no reply.
     *
     * @param string $hash Uppercase block hash.
     * @return array|null
     */
    private function readBlock($hash)
    {
        $body = json_encode(array('action' => 'block_info', 'json_block' => 'true', 'hash' => $hash));
        try {
            $reply = $this->httpClient->request('POST', (string) $this->getNodeUrl(), array('Content-Type' => 'application/json'), $body);
        } catch (\Exception $e) {
            return null;
        }
        if (200 !== $reply->getStatusCode()) {
            return null;
        }

        return Verifier::parse_block_info((string) $reply->getBody());
    }
}
