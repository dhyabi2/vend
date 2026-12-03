# frozen_string_literal: true

require 'json'
require 'net/http'
require 'uri'

module ActiveMerchantNano
  # Reads one block from the Nano node RPC the operator configured. Read only: no key, no seed, no send.
  class Node
    def initialize(url, open_timeout: 5, read_timeout: 10)
      raise ArgumentError, 'node_url must be https, or http to localhost.' unless Binding.node_url?(url)

      @uri = URI.parse(url.strip)
      @open_timeout = open_timeout
      @read_timeout = read_timeout
    end

    # The block_info reply for +hash+, or nil when the node answers an error, a non-200 or nothing.
    def block_info(hash)
      http = Net::HTTP.new(@uri.host, @uri.port)
      http.use_ssl = @uri.scheme == 'https'
      http.open_timeout = @open_timeout
      http.read_timeout = @read_timeout
      request = Net::HTTP::Post.new(@uri.request_uri, 'Content-Type' => 'application/json')
      request.body = JSON.generate('action' => 'block_info', 'json_block' => 'true', 'hash' => hash)
      response = http.request(request)
      return nil unless response.is_a?(Net::HTTPOK)

      Verifier.parse_block_info(response.body)
    rescue StandardError
      nil
    end
  end
end
