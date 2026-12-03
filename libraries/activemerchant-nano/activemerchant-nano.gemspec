# frozen_string_literal: true

require_relative 'lib/active_merchant_nano'

Gem::Specification.new do |s|
  s.name = 'activemerchant-nano'
  s.version = ActiveMerchantNano::VERSION
  s.summary = 'Nano (XNO) gateway for Active Merchant: the buyer pays the merchant account directly'
  s.description = 'ActiveMerchant::Billing::NanoGateway quotes an order in raw and settles it by reading the ' \
                  "buyer's send block from a node the merchant chooses. No processor account, no key, no seed."
  s.license = 'MIT'
  s.authors = ['dhyabi2']
  s.homepage = 'https://github.com/dhyabi2/vend/tree/main/libraries/activemerchant-nano'
  s.required_ruby_version = '>= 3.0'
  s.files = Dir['lib/**/*.rb'] + ['README.md']
  s.require_paths = ['lib']
  s.add_dependency 'activemerchant', '>= 1.100'
  s.add_development_dependency 'minitest', '>= 5'
end
