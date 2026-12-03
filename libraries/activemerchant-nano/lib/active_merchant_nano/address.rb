# frozen_string_literal: true

module ActiveMerchantNano
  # Nano account addresses: nano_ + 52 characters of public key + 8 characters of BLAKE2b-40 checksum.
  module Address
    ALPHABET = '13456789abcdefghijkmnopqrstuwxyz'
    PATTERN = /\A(?:nano|xrb)_([13][13-9a-km-uw-z]{59})\z/.freeze

    module_function

    def valid?(address)
      !public_key(address).nil?
    end

    # The 32-byte public key as uppercase hex, or nil when the address or its checksum is wrong.
    def public_key(address)
      match = PATTERN.match(address.to_s.strip)
      return nil unless match

      bits = match[1].each_char.map { |c| ALPHABET.index(c).to_s(2).rjust(5, '0') }.join
      key = [bits[4, 256]].pack('B*')
      checksum = [bits[260, 40]].pack('B*')
      return nil unless secure_equal(Blake2b.digest(key, 5).reverse, checksum)

      key.unpack1('H*').upcase
    end

    def from_public_key(hex)
      raise ArgumentError, 'A Nano public key is 32 bytes of hex.' unless hex.to_s.match?(/\A[0-9a-fA-F]{64}\z/)

      key = [hex].pack('H*')
      bits = '0000' + (key + Blake2b.digest(key, 5).reverse).unpack1('B*')
      'nano_' + bits.scan(/.{5}/).map { |chunk| ALPHABET[chunk.to_i(2)] }.join
    end

    # Whether two addresses name the same account (nano_/xrb_ prefixes compare equal); false for anything invalid.
    def same_account?(a, b)
      return false if a.nil? || b.nil?

      key = public_key(a)
      !key.nil? && key == public_key(b)
    end

    def secure_equal(a, b)
      return false unless a.bytesize == b.bytesize

      a.bytes.zip(b.bytes).reduce(0) { |acc, (x, y)| acc | (x ^ y) }.zero?
    end
  end
end
