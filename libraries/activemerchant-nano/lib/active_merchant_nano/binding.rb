# frozen_string_literal: true

require 'digest'
require 'uri'

module ActiveMerchantNano
  # Binds a payment to one order. A Nano send carries no memo, so the buyer sets the send's representative to an
  # account derived from the order (xno-binding v1, representative form):
  #   SHA256("xno-binding/v1/rep|" + order_key + "|" + pay_to + "|" + raw) read as a public key.
  # A block made for another order, another account or another amount carries another representative.
  module Binding
    DOMAIN = 'xno-binding/v1/rep|'
    ORDER_PREFIX = 'activemerchant:'

    module_function

    def order_key(order_id)
      id = order_id.to_s
      raise ArgumentError, 'An order_id is 1 to 128 of A-Z a-z 0-9 _ . : -.' unless id.match?(/\A[A-Za-z0-9_.:-]{1,128}\z/)

      ORDER_PREFIX + id
    end

    def representative(order_key, pay_to, raw)
      commitment = Digest::SHA256.hexdigest("#{DOMAIN}#{order_key}|#{pay_to}|#{Amount.normalize_raw(raw)}")
      Address.from_public_key(commitment)
    end

    # What the buyer is shown and what the merchant stores with the order, on the server.
    def quote(price:, currency:, rate:, pay_to:, order_key:)
      raise ArgumentError, 'The pay-to account is not a valid Nano address.' unless Address.valid?(pay_to)

      raw = Amount.raw_for_price(price, rate)
      {
        'pay_to' => pay_to,
        'raw' => raw,
        'xno' => Amount.raw_to_xno(raw),
        'price' => price.to_s,
        'currency' => currency.to_s.upcase,
        'representative' => representative(order_key, pay_to, raw)
      }
    end

    def uri(quote)
      "nano:#{quote['pay_to']}?amount=#{quote['raw']}&representative=#{quote['representative']}"
    end

    # A node URL the operator chose: https, or http only to this machine. No credentials in the URL.
    def node_url?(url)
      parsed = URI.parse(url.to_s.strip)
      return false if parsed.host.nil? || parsed.host.empty? || parsed.userinfo

      parsed.scheme == 'https' ||
        (parsed.scheme == 'http' && %w[localhost 127.0.0.1 ::1 [::1]].include?(parsed.host.downcase))
    rescue URI::InvalidURIError
      false
    end
  end
end
