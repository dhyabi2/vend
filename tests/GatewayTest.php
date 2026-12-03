<?php
/**
 * Part of omnipay-nano. Tests through omnipay/common: Omnipay::create('Nano'), purchase, completePurchase.
 *
 * @package OmnipayNano
 * @license MIT
 */

declare(strict_types=1);

namespace Omnipay\Nano\Tests;

use Nyholm\Psr7\Response;
use Omnipay\Common\Exception\InvalidRequestException;
use Omnipay\Common\Http\ClientInterface;
use Omnipay\Nano\Core\PdoClaimStore;
use Omnipay\Nano\Gateway;
use Omnipay\Omnipay;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Request as HttpRequest;

/**
 * Stands for the merchant's node: answers block_info with a fixed reply and records each request.
 */
final class FakeNode implements ClientInterface
{
    /** @var array<int,array{method:string,uri:string,body:string}> */
    public $calls = array();

    /** @var int */
    public $status = 200;

    /** @var string */
    public $reply;

    public function __construct(string $reply)
    {
        $this->reply = $reply;
    }

    public function request($method, $uri, array $headers = [], $body = null, $protocolVersion = '1.1'): ResponseInterface
    {
        $this->calls[] = array('method' => $method, 'uri' => (string) $uri, 'body' => (string) $body);
        return new Response($this->status, array('Content-Type' => 'application/json'), $this->reply);
    }
}

final class GatewayTest extends TestCase
{
    /** @var FakeNode */
    private $node;

    /** @var Gateway */
    private $gateway;

    protected function setUp(): void
    {
        $this->node = new FakeNode((string) json_encode(CoreTest::block()));
        $store = new PdoClaimStore(new \PDO('sqlite::memory:'));
        $store->createTable();
        $this->gateway = Omnipay::create('Nano', $this->node, new HttpRequest());
        $this->gateway->initialize(array(
            'payTo' => CoreTest::GENESIS,
            'nodeUrl' => 'https://node.example/rpc',
            'rate' => '0.8',
            'claimStore' => $store,
        ));
    }

    private function quote(string $id = 'order-1001'): array
    {
        return $this->gateway->purchase(array('amount' => '12.50', 'currency' => 'EUR', 'transactionId' => $id))->send()->getQuote();
    }

    private function complete(array $quote, string $id = 'order-1001')
    {
        return $this->gateway->completePurchase(array(
            'transactionId' => $id,
            'transactionReference' => CoreTest::HASH,
            'quote' => $quote,
        ))->send();
    }

    public function testOmnipayCreatesTheGateway(): void
    {
        $this->assertInstanceOf(Gateway::class, $this->gateway);
        $this->assertSame('Nano', $this->gateway->getName());
        $this->assertTrue($this->gateway->supportsPurchase());
        $this->assertTrue($this->gateway->supportsCompletePurchase());
    }

    public function testPurchaseQuotesWithoutAnyNetworkCall(): void
    {
        $response = $this->gateway->purchase(array('amount' => '12.50', 'currency' => 'EUR', 'transactionId' => 'order-1001'))->send();
        $this->assertFalse($response->isSuccessful());
        $this->assertTrue($response->isPending());
        $this->assertFalse($response->isRedirect());
        $this->assertSame(CoreTest::TEN_XNO, $response->getQuote()['raw']);
        $this->assertSame(CoreTest::REP, $response->getQuote()['representative']);
        $this->assertStringStartsWith('nano:' . CoreTest::GENESIS . '?amount=' . CoreTest::TEN_XNO, $response->getPaymentUri());
        $this->assertSame(array(), $this->node->calls);
    }

    public function testPurchaseNeedsTheMerchantsAccountAndRate(): void
    {
        $this->gateway->setPayTo('');
        $this->expectException(InvalidRequestException::class);
        $this->gateway->purchase(array('amount' => '12.50', 'currency' => 'EUR', 'transactionId' => 'order-1001'))->send();
    }

    public function testCompletePurchaseReadsTheBlockAndPaysOnce(): void
    {
        $quote = $this->quote();
        $response = $this->complete($quote);
        $this->assertTrue($response->isSuccessful());
        $this->assertSame('paid', $response->getCode());
        $this->assertSame(CoreTest::HASH, $response->getTransactionReference());
        $this->assertCount(1, $this->node->calls);
        $this->assertSame('https://node.example/rpc', $this->node->calls[0]['uri']);
        $this->assertSame(
            array('action' => 'block_info', 'json_block' => 'true', 'hash' => CoreTest::HASH),
            json_decode($this->node->calls[0]['body'], true)
        );
        $response->markSettled();

        $again = $this->complete($quote);
        $this->assertFalse($again->isSuccessful());
        $this->assertTrue($again->isRepeat());
        $this->assertCount(1, $this->node->calls);
    }

    public function testTheSameBlockCannotPayASecondOrder(): void
    {
        $this->complete($this->quote())->markSettled();
        $replay = $this->complete($this->quote('order-1002'), 'order-1002');
        $this->assertFalse($replay->isSuccessful());
        $this->assertSame('refused', $replay->getCode());
        $this->assertSame('used', $replay->getMessage());
    }

    public function testASecondBlockForAPaidOrderIsRefusedAndARepeatSaysWhetherItWasSettled(): void
    {
        $quote = $this->quote();
        $paid = $this->complete($quote);
        $this->assertTrue($paid->isSuccessful());

        $again = $this->complete($quote);
        $this->assertTrue($again->isRepeat());
        $this->assertFalse($again->isFulfilled());
        $this->assertSame('in_progress', $again->getMessage());

        $second = $this->gateway->completePurchase(array(
            'transactionId' => 'order-1001',
            'transactionReference' => CoreTest::HASH_B,
            'quote' => $quote,
        ))->send();
        $this->assertFalse($second->isSuccessful());
        $this->assertSame('refused', $second->getCode());
        $this->assertSame('order_paid', $second->getMessage());
        $this->assertCount(1, $this->node->calls);

        $paid->markSettled();
        $this->assertTrue($this->complete($quote)->isFulfilled());
    }

    public function testANodeErrorOrUnconfirmedBlockDoesNotPay(): void
    {
        $this->node->reply = '{"error":"Block not found"}';
        $this->assertSame('no_block', $this->complete($this->quote())->getMessage());
        $this->node->reply = (string) json_encode(CoreTest::block(array('confirmed' => 'false')));
        $this->assertSame('unconfirmed', $this->complete($this->quote())->getMessage());
        $this->node->reply = (string) json_encode(CoreTest::block());
        $this->node->status = 500;
        $this->assertSame('no_block', $this->complete($this->quote())->getMessage());
    }

    public function testCompletePurchaseRefusesAPlainHttpNode(): void
    {
        $this->gateway->setNodeUrl('http://node.example/rpc');
        $this->expectException(InvalidRequestException::class);
        $this->complete($this->quote());
    }

    public function testCompletePurchaseRefusesWithoutAClaimStore(): void
    {
        $gateway = Omnipay::create('Nano', $this->node, new HttpRequest());
        $gateway->initialize(array('payTo' => CoreTest::GENESIS, 'nodeUrl' => 'https://node.example/rpc', 'rate' => '0.8'));
        $quote = $gateway->purchase(array('amount' => '12.50', 'currency' => 'EUR', 'transactionId' => 'order-1001'))->send()->getQuote();
        $this->expectException(InvalidRequestException::class);
        $gateway->completePurchase(array('transactionId' => 'order-1001', 'transactionReference' => CoreTest::HASH, 'quote' => $quote))->send();
        $this->assertSame(array(), $this->node->calls);
    }

    public function testOnlyAPaidSettleCanBeMarked(): void
    {
        $this->node->reply = (string) json_encode(CoreTest::block(array('amount' => '1')));
        $response = $this->complete($this->quote());
        $this->assertSame('underpaid', $response->getMessage());
        $this->expectException(\LogicException::class);
        $response->markSettled();
    }
}
