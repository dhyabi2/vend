# frozen_string_literal: true

require 'active_merchant_nano'

module ActiveMerchant #:nodoc:
  module Billing #:nodoc:
    # Nano (XNO): the buyer sends XNO straight to the merchant's own account; +purchase+ reads the send block from a
    # node the merchant chooses and checks it. No processor account, no API key, no seed or private key anywhere.
    #
    #   gateway = ActiveMerchant::Billing::NanoGateway.new(
    #     pay_to: 'nano_...',                 # the merchant's own account (checksum-validated)
    #     node_url: 'https://node.example',   # any Nano node RPC: https, or http to localhost
    #     rate: '0.8',                        # XNO for one unit of the order currency
    #     claim_store: ActiveMerchantNano::FileClaimStore.new('/var/lib/shop/nano-claims.pstore')
    #   )
    #   quote = gateway.quote(1250, order_id: 'R1001', currency: 'EUR').params['quote']   # keep it with the order
    #   response = gateway.purchase(1250, block_hash, order_id: 'R1001', currency: 'EUR', quote: stored_quote)
    #   if response.success? then fulfil; gateway.mark_settled(response.authorization) end
    class NanoGateway < Gateway
      self.supported_countries = []
      self.default_currency = 'USD'
      self.money_format = :cents
      self.homepage_url = 'https://nano.org'
      self.display_name = 'Nano (XNO)'

      MESSAGES = {
        nil => 'Paid',
        'order_paid' => 'This order was already paid by another block',
        'bad_hash' => 'Not a block hash',
        'bad_quote' => 'The stored quote does not belong to this order and amount',
        'used' => 'This block already paid another order',
        'no_block' => 'The node did not return this block',
        'unconfirmed' => 'The block is not confirmed yet',
        'not_send' => 'The block is not a send',
        'bad_amount' => 'The block amount is unreadable',
        'wrong_account' => 'The block does not pay this merchant account',
        'underpaid' => 'The block pays less than the order',
        'not_bound' => 'The block was not made for this order'
      }.freeze

      def initialize(options = {})
        requires!(options, :pay_to, :node_url, :rate, :claim_store)
        raise ArgumentError, 'pay_to is not a valid Nano address' unless ActiveMerchantNano::Address.valid?(options[:pay_to])
        raise ArgumentError, 'node_url must be https, or http to localhost' unless ActiveMerchantNano::Binding.node_url?(options[:node_url])

        ActiveMerchantNano::Amount.raw_for_price('1', options[:rate]) # a bad rate fails here, not at checkout
        super
        @read_block = options[:block_reader] || ActiveMerchantNano::Node.new(options[:node_url]).method(:block_info)
      end

      # The amount to ask for. Store params['quote'] with the order, on the server; show the buyer its xno,
      # pay_to and representative (or params['uri']).
      def quote(money, options = {})
        requires!(options, :order_id)
        quote = ActiveMerchantNano::Binding.quote(
          price: price(money), currency: options[:currency] || currency(money), rate: @options[:rate],
          pay_to: @options[:pay_to], order_key: ActiveMerchantNano::Binding.order_key(options[:order_id])
        )
        Response.new(true, 'Quoted', { 'quote' => quote, 'uri' => ActiveMerchantNano::Binding.uri(quote) },
                     test: test?)
      end

      # +block_hash+ is the hash of the buyer's send. +options[:quote]+ is the quote stored at checkout, never
      # one taken from the buyer's request. Succeeds once per order, ever: the same block again answers
      # params['status'] repeat (params['fulfilled'] tells whether mark_settled was called), another block for a paid
      # order is refused order_paid.
      def purchase(money, block_hash, options = {})
        requires!(options, :order_id, :quote)
        order_key = ActiveMerchantNano::Binding.order_key(options[:order_id])
        stored = options[:quote]
        result =
          if !stored.is_a?(Hash) || stored['price'] != price(money) || stored['currency'] != (options[:currency] || currency(money)).to_s.upcase
            ActiveMerchantNano::Settlement::Result.new(status: :refused, reason: 'bad_quote', hash: nil)
          else
            ActiveMerchantNano::Settlement.new(@options[:claim_store], @read_block).settle(order_key, stored, block_hash.to_s)
          end
        Response.new(
          result.status == :paid,
          result.status == :repeat && result.reason.nil? ? 'Already paid' : MESSAGES.fetch(result.reason, result.reason),
          { 'status' => result.status.to_s, 'reason' => result.reason, 'block_hash' => result.hash,
            'fulfilled' => result.fulfilled == true },
          authorization: result.hash, test: test?, error_code: result.status == :paid ? nil : (result.reason || 'repeat')
        )
      end

      # Call after the order was fulfilled on a successful purchase; a later repeat then answers fulfilled true.
      def mark_settled(block_hash)
        @options[:claim_store].mark_done(block_hash)
      end

      private

      # Minor units to a decimal String with integer arithmetic (1250 -> "12.50").
      def price(money)
        raise ArgumentError, 'money must be a positive Integer in cents' unless money.is_a?(Integer) && money.positive?

        whole, cents = money.divmod(100)
        "#{whole}.#{cents.to_s.rjust(2, '0')}" # not format(): Gateway defines its own format helper
      end
    end
  end
end
