# frozen_string_literal: true

module ActiveMerchantNano
  # Settles one order with one submitted block hash: the checks, then a claim that holds once.
  #
  # Confirmed send, to the quote's pay_to, at least the quote's raw, bound to this order, settled once: one block
  # pays one order, and one order is answered :paid once, ever, whichever block pays it. The application fulfils
  # the order only on :paid and may then call mark_done. A :repeat answer means this block already paid this order;
  # an application that stopped between :paid and fulfilling recovers from it (Result#fulfilled is false until
  # mark_done). A second block for a paid order is refused 'order_paid' (that money arrived; it is the merchant's
  # to return by hand).
  class Settlement
    Result = Struct.new(:status, :reason, :hash, :fulfilled, keyword_init: true)

    def initialize(store, read_block)
      @store = store
      @read_block = read_block
    end

    # +quote+ is the Hash stored with the order at checkout (Binding.quote), never one taken from the buyer.
    def settle(order_key, quote, hash)
      return result(:refused, 'bad_hash', nil) unless Verifier.block_hash?(hash)

      hash = hash.strip.upcase
      return result(:refused, 'bad_quote', hash) unless quote_intact?(order_key, quote)

      state = Verifier.claim_state(@store.find(hash), order_key)
      return result(:refused, 'used', hash) if state == :used
      return repeat(hash) if state == :repeat
      return result(:refused, 'order_paid', hash) if paid_by_other?(order_key, hash)

      block = @read_block.call(hash)
      return result(:refused, 'no_block', hash) unless block.is_a?(Hash)

      reason = Verifier.refusal(block, pay_to: quote['pay_to'], raw: quote['raw'],
                                       representative: quote['representative'])
      return result(:refused, reason, hash) if reason

      if state == :new && !@store.insert(hash, order_key) &&
         Verifier.claim_state(@store.find(hash), order_key) == :used
        # Lost a race: another order's request claimed the hash between find and insert.
        return result(:refused, 'used', hash)
      end
      unless @store.take(hash, order_key)
        # Lost a race: this block (repeat) or another block (order_paid) completed the order first.
        return result(:refused, 'order_paid', hash) if paid_by_other?(order_key, hash)

        return repeat(hash)
      end

      result(:paid, nil, hash)
    end

    private

    def paid_by_other?(order_key, hash)
      paid_by = @store.order_hash(order_key)
      !paid_by.nil? && paid_by != hash
    end

    def repeat(hash)
      row = @store.find(hash)
      Result.new(status: :repeat, reason: nil, hash: hash, fulfilled: row ? row['fulfilled'] == true : false)
    end

    # The quote must still be the one this order's binding was made from.
    def quote_intact?(order_key, quote)
      return false unless quote.is_a?(Hash)

      pay_to = quote['pay_to'].to_s
      raw = quote['raw'].to_s
      Address.valid?(pay_to) && Amount.raw?(raw) &&
        quote['representative'] == Binding.representative(order_key, pay_to, raw)
    end

    def result(status, reason, hash)
      Result.new(status: status, reason: reason, hash: hash)
    end
  end
end
