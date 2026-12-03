# frozen_string_literal: true

require 'minitest/autorun'
require 'tmpdir'
require_relative '../lib/active_merchant_nano'

# Vectors computed independently with Python's hashlib (blake2b digest_size=5, sha256) and a separate base32
# encoder, not with this code.
module NanoVectors
  GENESIS = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3'
  GENESIS_KEY = 'E89208DD038FBB269987689621D52292AE9C35941A7484756ECCED92A65093BA'
  BURN = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp'
  TEN_XNO = '10000000000000000000000000000000'
  REP_R1001 = 'nano_1gka4xt44mckkwzftmfdthh7wkeejhzhtt5ue3f17fr8m7pytd36i7erfuqs'
  REP_R1002 = 'nano_31xdd3reaxfxytduxmsom7sj8fj9oti3rt6rc6i6tftw3goen61cicmfat1z'
  HASH = 'A' * 64
  OTHER_HASH = 'B' * 64

  def block(overrides = {})
    contents = { 'link_as_account' => GENESIS, 'representative' => REP_R1001, 'subtype' => 'send' }
    base = { 'confirmed' => 'true', 'subtype' => 'send', 'block_account' => BURN, 'amount' => TEN_XNO,
             'contents' => contents }
    base.merge(overrides) { |key, old, new| key == 'contents' ? old.merge(new) : new }
  end

  def quote_for(order_id = 'R1001')
    ActiveMerchantNano::Binding.quote(price: '12.50', currency: 'EUR', rate: '0.8', pay_to: GENESIS,
                                      order_key: ActiveMerchantNano::Binding.order_key(order_id))
  end
end

class Blake2bAndAddressTest < Minitest::Test
  include NanoVectors
  B = ActiveMerchantNano::Blake2b
  A = ActiveMerchantNano::Address

  def test_blake2b_rfc_vector_and_short_outputs
    assert_equal 'ba80a53f981c4d0d6a2797b69f12f6e94c212f14685ac4b74b12bb6fdbffa2d1' \
                 '7d87c5392aab792dc252d5de4533cc9518d38aa8dbf1925ab92386edd4009923', B.digest('abc', 64).unpack1('H*')
    assert_equal '7d64c5272e', B.digest('', 5).unpack1('H*')
    assert_equal '2691170854', B.digest((0...200).map(&:chr).join, 5).unpack1('H*') # two blocks
    assert_raises(ArgumentError) { B.digest('x', 0) }
  end

  def test_address_checksum_round_trip
    assert_equal GENESIS_KEY, A.public_key(GENESIS)
    assert_equal GENESIS, A.from_public_key(GENESIS_KEY)
    assert A.valid?(GENESIS.sub('nano_', 'xrb_'))
    assert A.same_account?(GENESIS, GENESIS.sub('nano_', 'xrb_'))
    refute A.valid?(GENESIS[0..-2] + '1')   # checksum broken
    refute A.valid?(GENESIS[0..-2])         # too short
    refute A.valid?('nano_' + '0' * 60)     # outside the alphabet
    refute A.same_account?(GENESIS, nil)
  end
end

class AmountAndBindingTest < Minitest::Test
  include NanoVectors
  M = ActiveMerchantNano::Amount
  Bi = ActiveMerchantNano::Binding

  def test_raw_is_derived_from_10_pow_30
    assert_equal 10**30, M::RAW_PER_XNO
    assert_equal TEN_XNO, M.xno_to_raw('10').to_s
    assert_equal TEN_XNO, M.raw_for_price('12.50', '0.8')
    assert_equal '1', M.raw_for_price('0.0001', '0.00000000000000000000000001')
    assert_equal '0.000001', M.raw_to_xno('1000000000000000000000000')
    assert_equal '10', M.raw_to_xno(TEN_XNO)
  end

  def test_amount_refusals
    assert_raises(ArgumentError) { M.raw_for_price('0', '1') }
    assert_raises(ArgumentError) { M.raw_for_price('1', '0') }
    assert_raises(ArgumentError) { M.raw_for_price('1.00001', '1') }
    assert_raises(ArgumentError) { M.raw_for_price('-1', '1') }
    assert_raises(ArgumentError) { M.raw_for_price('1e3', '1') }
    assert_raises(ArgumentError) { M.raw_for_price('999999999', '999999999') } # above 2^128 - 1
    refute M.raw?('1.5')
    refute M.raw?(10)
    assert M.at_least?(TEN_XNO, TEN_XNO)
    refute M.at_least?('9' * 31, TEN_XNO)
  end

  def test_binding_vectors_and_what_changes_them
    assert_equal REP_R1001, Bi.representative(Bi.order_key('R1001'), GENESIS, TEN_XNO)
    assert_equal REP_R1002, Bi.representative(Bi.order_key('R1002'), GENESIS, TEN_XNO)
    refute_equal REP_R1001, Bi.representative(Bi.order_key('R1001'), BURN, TEN_XNO)
    refute_equal REP_R1001, Bi.representative(Bi.order_key('R1001'), GENESIS, TEN_XNO.succ)
    quote = quote_for
    assert_equal TEN_XNO, quote['raw']
    assert_equal '10', quote['xno']
    assert_equal REP_R1001, quote['representative']
    assert_equal "nano:#{GENESIS}?amount=#{TEN_XNO}&representative=#{REP_R1001}", Bi.uri(quote)
    assert_raises(ArgumentError) { Bi.order_key('bad id') }
    assert_raises(ArgumentError) { Bi.quote(price: '1', currency: 'EUR', rate: '1', pay_to: GENESIS[0..-2] + '1', order_key: 'k') }
  end

  def test_node_url
    assert Bi.node_url?('https://node.example/proxy')
    assert Bi.node_url?('http://127.0.0.1:7076')
    assert Bi.node_url?('http://localhost:7076')
    refute Bi.node_url?('http://node.example')
    refute Bi.node_url?('https://user:pw@node.example')
    refute Bi.node_url?('ftp://node.example')
    refute Bi.node_url?('not a url')
  end
end

class VerifierTest < Minitest::Test
  include NanoVectors
  V = ActiveMerchantNano::Verifier

  def refusal(block_info)
    V.refusal(block_info, pay_to: GENESIS, raw: TEN_XNO, representative: REP_R1001)
  end

  def test_pays_and_each_refusal
    assert_nil refusal(block)
    assert_nil refusal(block('amount' => '1' + TEN_XNO)) # overpaid is paid
    assert_nil refusal(block('confirmed' => true))
    {
      'unconfirmed' => block('confirmed' => 'false'),
      'not_send' => block('subtype' => 'receive'),
      'bad_amount' => block('amount' => '10.5'),
      'wrong_account' => block('contents' => { 'link_as_account' => BURN }),
      'underpaid' => block('amount' => '9' * 31),
      'not_bound' => block('contents' => { 'representative' => REP_R1002 })
    }.each { |reason, info| assert_equal reason, refusal(info), reason }
  end

  def test_parse_block_info
    assert_nil V.parse_block_info('{"error":"Block not found"}')
    assert_nil V.parse_block_info('not json')
    assert_nil V.parse_block_info('[]')
    assert_equal 'send', V.parse_block_info(JSON.generate(block))['subtype']
    assert V.block_hash?(HASH)
    refute V.block_hash?('G' * 64)
  end
end

class SettlementTest < Minitest::Test
  include NanoVectors

  def setup
    @dir = Dir.mktmpdir
    @path = File.join(@dir, 'claims.pstore')
    @store = ActiveMerchantNano::FileClaimStore.new(@path)
    @blocks = { HASH => block }
  end

  def teardown
    FileUtils.remove_entry(@dir)
  end

  def settlement(store = @store)
    ActiveMerchantNano::Settlement.new(store, ->(hash) { @blocks[hash] })
  end

  def key(id = 'R1001')
    ActiveMerchantNano::Binding.order_key(id)
  end

  def test_pays_once_then_repeat_and_survives_a_restart
    assert_equal :paid, settlement.settle(key, quote_for, HASH.downcase).status
    @store.mark_done(HASH)
    restarted = ActiveMerchantNano::FileClaimStore.new(@path) # a new process reading the same file
    assert_equal :repeat, settlement(restarted).settle(key, quote_for, HASH).status
  end

  def test_one_block_cannot_pay_a_second_order_even_after_restart
    assert_equal :paid, settlement.settle(key, quote_for, HASH).status
    restarted = ActiveMerchantNano::FileClaimStore.new(@path)
    # Even a block that also matched order R1002 is refused once R1001 claimed it.
    @blocks[HASH] = block('contents' => { 'representative' => REP_R1002 })
    result = settlement(restarted).settle(key('R1002'), quote_for('R1002'), HASH)
    assert_equal [:refused, 'used'], [result.status, result.reason]
  end

  def test_a_block_for_another_order_is_not_bound
    result = settlement.settle(key('R1002'), quote_for('R1002'), HASH)
    assert_equal [:refused, 'not_bound'], [result.status, result.reason]
    assert_nil @store.find(HASH) # a refused block is not claimed
  end

  def test_refusals_before_the_node
    assert_equal 'bad_hash', settlement.settle(key, quote_for, 'xyz').reason
    tampered = quote_for.merge('raw' => '1')
    assert_equal 'bad_quote', settlement.settle(key, tampered, HASH).reason
    assert_equal 'bad_quote', settlement.settle(key, nil, HASH).reason
    assert_equal 'no_block', settlement.settle(key, quote_for, OTHER_HASH).reason
  end

  def test_unconfirmed_then_confirmed
    @blocks[HASH] = block('confirmed' => 'false')
    assert_equal 'unconfirmed', settlement.settle(key, quote_for, HASH).reason
    @blocks[HASH] = block
    assert_equal :paid, settlement.settle(key, quote_for, HASH).status
  end

  # PR agent 1 run 554, LOW 1: two confirmed sends bound to one order used to answer paid, paid.
  def test_one_order_two_blocks_is_paid_once
    @blocks[OTHER_HASH] = block
    reads = []
    counting = ActiveMerchantNano::Settlement.new(@store, ->(hash) { reads << hash; @blocks[hash] })
    assert_equal :paid, counting.settle(key, quote_for, HASH).status
    result = counting.settle(key, quote_for, OTHER_HASH)
    assert_equal [:refused, 'order_paid'], [result.status, result.reason]
    assert_equal [HASH], reads # refused before the node is read
    restarted = ActiveMerchantNano::FileClaimStore.new(@path)
    assert_equal 'order_paid', settlement(restarted).settle(key, quote_for, OTHER_HASH).reason
    assert_equal HASH, restarted.order_hash(key)
    assert_equal :repeat, settlement(restarted).settle(key, quote_for, HASH).status
  end

  # PR agent 1 run 554, LOW 2: after 600 s without mark_done the same block answered paid again. Now there is no
  # lease: paid is answered once, and the repeat tells a restarted application whether it fulfilled.
  def test_paid_is_never_given_twice_and_repeat_says_fulfilled
    assert_equal :paid, settlement.settle(key, quote_for, HASH).status
    restarted = ActiveMerchantNano::FileClaimStore.new(@path) # the first process stopped before fulfilling
    again = settlement(restarted).settle(key, quote_for, HASH)
    assert_equal [:repeat, nil, false], [again.status, again.reason, again.fulfilled]
    restarted.mark_done(HASH)
    assert_equal true, settlement(restarted).settle(key, quote_for, HASH).fulfilled
    assert_equal({ 'order_key' => key, 'done' => true, 'fulfilled' => true }, restarted.find(HASH))
  end

  def test_mark_done_before_paid_records_nothing
    @store.insert(HASH, key)
    @store.mark_done(HASH)
    assert_equal false, @store.find(HASH)['fulfilled']
    assert_equal :paid, settlement.settle(key, quote_for, HASH).status
  end

  # Sixteen real processes settle one order with sixteen different bound blocks at once: exactly one is paid.
  def test_sixteen_processes_one_order_sixteen_blocks_one_winner
    skip 'fork not available' unless Process.respond_to?(:fork)

    hashes = 16.times.map { |i| format('%064X', i + 1) }
    hashes.each { |h| @blocks[h] = block }
    readers = hashes.map do |h|
      reader, writer = IO.pipe
      pid = fork do
        reader.close
        store = ActiveMerchantNano::FileClaimStore.new(@path)
        result = settlement(store).settle(key, quote_for, h)
        writer.write("#{result.status}:#{result.reason}")
        writer.close
        exit!(0)
      end
      writer.close
      [pid, reader]
    end
    statuses = readers.map do |pid, reader|
      Process.wait(pid)
      reader.read.tap { reader.close }
    end
    assert_equal 1, statuses.count('paid:'), statuses.inspect
    assert_equal 15, statuses.count('refused:order_paid'), statuses.inspect
    assert hashes.include?(ActiveMerchantNano::FileClaimStore.new(@path).order_hash(key))
  end

  # Sixteen real processes settle the same order with the same block at once: exactly one answers paid.
  def test_sixteen_processes_one_winner
    skip 'fork not available' unless Process.respond_to?(:fork)

    readers = 16.times.map do
      reader, writer = IO.pipe
      pid = fork do
        reader.close
        store = ActiveMerchantNano::FileClaimStore.new(@path)
        writer.write(settlement(store).settle(key, quote_for, HASH).status.to_s)
        writer.close
        exit!(0)
      end
      writer.close
      [pid, reader]
    end
    statuses = readers.map do |pid, reader|
      Process.wait(pid)
      reader.read.tap { reader.close }
    end
    assert_equal 1, statuses.count('paid'), statuses.inspect
    assert_equal 15, statuses.count('repeat'), statuses.inspect
  end

  # The same race for sixteen different orders with one block: exactly one order gets it.
  def test_sixteen_orders_one_block_one_winner
    skip 'fork not available' unless Process.respond_to?(:fork)

    readers = 16.times.map do |i|
      reader, writer = IO.pipe
      id = "R#{2000 + i}"
      pid = fork do
        reader.close
        q = quote_for(id)
        @blocks[HASH] = block('contents' => { 'representative' => q['representative'] })
        store = ActiveMerchantNano::FileClaimStore.new(@path)
        result = settlement(store).settle(key(id), q, HASH)
        writer.write("#{result.status}:#{result.reason}")
        writer.close
        exit!(0)
      end
      writer.close
      [pid, reader]
    end
    statuses = readers.map do |pid, reader|
      Process.wait(pid)
      reader.read.tap { reader.close }
    end
    assert_equal 1, statuses.count('paid:'), statuses.inspect
    assert_equal 15, statuses.count('refused:used'), statuses.inspect
  end
end
