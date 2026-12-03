# frozen_string_literal: true

module ActiveMerchantNano
  # Amounts in raw, the integer unit of a Nano block: 1 XNO = 10**30 raw. Integer arithmetic only, never a Float.
  module Amount
    RAW_DECIMALS = 30
    RAW_PER_XNO = 10**RAW_DECIMALS
    PRICE_DECIMALS = 4
    RATE_DECIMALS = RAW_DECIMALS - PRICE_DECIMALS
    MAX_RAW = 2**128 - 1

    module_function

    def xno_to_raw(xno)
      scale(xno, RAW_DECIMALS, 'An XNO amount')
    end

    def raw_to_xno(raw)
      whole, fraction = normalize_raw(raw).divmod(RAW_PER_XNO)
      return whole.to_s if fraction.zero?

      "#{whole}.#{fraction.to_s.rjust(RAW_DECIMALS, '0').sub(/0+\z/, '')}"
    end

    # The raw owed for +price+ (a decimal String in the order's currency, up to 4 places) at +rate+ (XNO for one
    # unit of that currency, up to 26 places): price * 10**4 times rate * 10**26 is exactly the raw, no division.
    def raw_for_price(price, rate)
      price_scaled = scale(price, PRICE_DECIMALS, 'A price')
      rate_scaled = scale(rate, RATE_DECIMALS, 'A rate')
      raise ArgumentError, 'A Nano payment needs a positive price.' if price_scaled.zero?
      raise ArgumentError, 'A rate must be positive.' if rate_scaled.zero?

      raw = price_scaled * rate_scaled
      raise ArgumentError, 'The Nano amount for this price exceeds what one account can hold.' if raw > MAX_RAW

      raw.to_s
    end

    def raw?(value)
      value.is_a?(String) && value.strip.match?(/\A\d{1,39}\z/) && value.strip.to_i <= MAX_RAW
    end

    def normalize_raw(value)
      raise ArgumentError, 'A raw amount is an integer String of 1 to 39 digits.' unless raw?(value)

      value.strip.to_i
    end

    def at_least?(paid, required)
      normalize_raw(paid) >= normalize_raw(required)
    end

    def scale(decimal, places, what)
      match = /\A(\d+)(?:\.(\d+))?\z/.match(decimal.to_s.strip)
      raise ArgumentError, "#{what} is a non-negative decimal." unless match

      fraction = (match[2] || '').sub(/0+\z/, '')
      raise ArgumentError, "#{what} has more than #{places} decimal places." if fraction.length > places

      (match[1] + fraction.ljust(places, '0')).to_i
    end
  end
end
