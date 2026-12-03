# frozen_string_literal: true

require 'json'

module ActiveMerchantNano
  # Decides whether a node's block_info reply (json_block true) pays one order. No network and no key.
  module Verifier
    module_function

    def block_hash?(hash)
      hash.is_a?(String) && hash.strip.match?(/\A[0-9A-Fa-f]{64}\z/)
    end

    # The decoded reply, or nil for an error object or anything that is not a block.
    def parse_block_info(body)
      data = JSON.parse(body.to_s)
      return nil unless data.is_a?(Hash) && !data.key?('error') && data['contents'].is_a?(Hash)

      data
    rescue JSON::ParserError
      nil
    end

    # Why the block does not pay the order, as a reason String, or nil when it does.
    def refusal(block_info, pay_to:, raw:, representative:)
      contents = block_info['contents'].is_a?(Hash) ? block_info['contents'] : {}
      amount = block_info['amount']
      subtype = block_info['subtype'] || contents['subtype']
      if ![true, 'true'].include?(block_info['confirmed'])
        'unconfirmed'
      elsif subtype != 'send' || !block_info['block_account'].is_a?(String)
        'not_send'
      elsif !Amount.raw?(amount)
        'bad_amount'
      elsif !Address.same_account?(contents['link_as_account'], pay_to)
        'wrong_account'
      elsif !Amount.at_least?(amount, raw)
        'underpaid'
      elsif !Address.same_account?(contents['representative'], representative)
        'not_bound'
      end
    end

    # What an existing claim of a block hash means for a new claim by +order_key+:
    # :new (unclaimed), :resume (this order, not completed), :repeat (this order, completed) or :used (another order).
    def claim_state(existing, order_key)
      return :new if existing.nil?
      return :used if existing['order_key'] != order_key

      existing['done'] ? :repeat : :resume
    end
  end
end
