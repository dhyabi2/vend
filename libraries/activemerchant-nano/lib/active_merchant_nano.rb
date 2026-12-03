# frozen_string_literal: true

# The Nano core: no dependency beyond Ruby's standard library. The Active Merchant gateway is in
# active_merchant/billing/gateways/nano.rb and loads this file.
require_relative 'active_merchant_nano/blake2b'
require_relative 'active_merchant_nano/address'
require_relative 'active_merchant_nano/amount'
require_relative 'active_merchant_nano/binding'
require_relative 'active_merchant_nano/verifier'
require_relative 'active_merchant_nano/claim_store'
require_relative 'active_merchant_nano/node'
require_relative 'active_merchant_nano/settlement'

module ActiveMerchantNano
  VERSION = '0.1.0'
end
