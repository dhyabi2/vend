# frozen_string_literal: true

require 'minitest/autorun'
require 'socket'
require 'tmpdir'
require_relative 'core_test' # vectors and helpers; its tests run here too

begin
  require 'active_merchant'
  $LOAD_PATH.unshift File.expand_path('../lib', __dir__)
  require 'active_merchant/billing/gateways/nano'
rescue LoadError
  warn 'activemerchant is not installed: the gateway tests are skipped'
end

# A one-request-at-a-time loopback node that answers block_info from a Hash, and records each request body.
class LoopbackNode
  attr_reader :url, :requests

  def initialize(blocks)
    @blocks = blocks
    @requests = []
    @server = TCPServer.new('127.0.0.1', 0)
    @url = "http://127.0.0.1:#{@server.addr[1]}"
    @thread = Thread.new { loop { serve(@server.accept) } }
  end

  def stop
    @thread.kill
    @server.close
  end

  private

  def serve(client)
    length = 0
    while (line = client.gets) && line != "\r\n"
      length = line.split(':', 2)[1].to_i if line.downcase.start_with?('content-length:')
    end
    body = client.read(length)
    @requests << JSON.parse(body)
    hash = @requests.last['hash']
    reply = @blocks.key?(hash) ? JSON.generate(@blocks[hash]) : '{"error":"Block not found"}'
    client.write("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: #{reply.bytesize}\r\n" \
                 "Connection: close\r\n\r\n#{reply}")
  ensure
    client.close
  end
end

class NanoGatewayTest < Minitest::Test
  include NanoVectors

  def setup
    skip 'activemerchant is not installed' unless defined?(ActiveMerchant::Billing::NanoGateway)
    @dir = Dir.mktmpdir
    @node = LoopbackNode.new(HASH => block)
    @gateway = gateway
  end

  def teardown
    @node&.stop
    FileUtils.remove_entry(@dir) if @dir
  end

  def gateway(overrides = {})
    ActiveMerchant::Billing::NanoGateway.new({
      pay_to: GENESIS, node_url: @node.url, rate: '0.8',
      claim_store: ActiveMerchantNano::FileClaimStore.new(File.join(@dir, 'claims.pstore'))
    }.merge(overrides))
  end

  def stored_quote
    @gateway.quote(1250, order_id: 'R1001', currency: 'EUR').params['quote']
  end

  def test_quote_derives_raw_and_binding
    response = @gateway.quote(1250, order_id: 'R1001', currency: 'eur')
    assert response.success?
    assert_equal TEN_XNO, response.params['quote']['raw']
    assert_equal '12.50', response.params['quote']['price']
    assert_equal 'EUR', response.params['quote']['currency']
    assert_equal REP_R1001, response.params['quote']['representative']
    assert_equal "nano:#{GENESIS}?amount=#{TEN_XNO}&representative=#{REP_R1001}", response.params['uri']
    assert_empty @node.requests # a quote reads no node
  end

  def test_purchase_reads_the_configured_node_and_pays_once
    response = @gateway.purchase(1250, HASH.downcase, order_id: 'R1001', currency: 'EUR', quote: stored_quote)
    assert response.success?, response.message
    assert_equal HASH, response.authorization
    assert_equal [{ 'action' => 'block_info', 'json_block' => 'true', 'hash' => HASH }], @node.requests
    @gateway.mark_settled(response.authorization)

    again = gateway.purchase(1250, HASH, order_id: 'R1001', currency: 'EUR', quote: stored_quote) # new instance
    refute again.success?
    assert_equal 'repeat', again.params['status']
    assert_equal 'Already paid', again.message
    assert_equal true, again.params['fulfilled']
  end

  def test_a_second_block_for_a_paid_order_is_refused_without_a_node_read
    @node.stop
    @node = LoopbackNode.new(HASH => block, OTHER_HASH => block)
    @gateway = gateway(node_url: @node.url)
    first = @gateway.purchase(1250, HASH, order_id: 'R1001', currency: 'EUR', quote: stored_quote)
    assert first.success?, first.message
    second = gateway(node_url: @node.url).purchase(1250, OTHER_HASH, order_id: 'R1001', currency: 'EUR', quote: stored_quote)
    refute second.success?
    assert_equal %w[refused order_paid], second.params.values_at('status', 'reason')
    assert_equal 'This order was already paid by another block', second.message
    assert_equal [HASH], @node.requests.map { |r| r['hash'] }
    unfulfilled = @gateway.purchase(1250, HASH, order_id: 'R1001', currency: 'EUR', quote: stored_quote)
    assert_equal ['repeat', false], unfulfilled.params.values_at('status', 'fulfilled')
  end

  def test_purchase_refusals
    other = @gateway.purchase(1250, HASH, order_id: 'R1002', currency: 'EUR',
                                           quote: @gateway.quote(1250, order_id: 'R1002', currency: 'EUR').params['quote'])
    assert_equal %w[refused not_bound], other.params.values_at('status', 'reason')
    assert_equal 'not_bound', other.error_code

    changed_total = @gateway.purchase(1300, HASH, order_id: 'R1001', currency: 'EUR', quote: stored_quote)
    assert_equal 'bad_quote', changed_total.params['reason']
    changed_currency = @gateway.purchase(1250, HASH, order_id: 'R1001', currency: 'USD', quote: stored_quote)
    assert_equal 'bad_quote', changed_currency.params['reason']
    missing = @gateway.purchase(1250, OTHER_HASH, order_id: 'R1001', currency: 'EUR', quote: stored_quote)
    assert_equal 'no_block', missing.params['reason']
  end

  def test_configuration_is_checked_at_construction
    assert_raises(ArgumentError) { gateway(pay_to: GENESIS[0..-2] + '1') }
    assert_raises(ArgumentError) { gateway(node_url: 'http://node.example') }
    assert_raises(ArgumentError) { gateway(rate: '0') }
    assert_raises(ArgumentError) { ActiveMerchant::Billing::NanoGateway.new(pay_to: GENESIS) }
    assert_raises(ArgumentError) { @gateway.quote(12.5, order_id: 'R1001') }
  end
end
