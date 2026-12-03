# frozen_string_literal: true

require 'pstore'

module ActiveMerchantNano
  # Durable record of which block hash paid which order: one block pays one order, and one order is paid once,
  # also after a restart.
  #
  # Any object with these five methods can be passed as the claim store (an ActiveRecord model with the block
  # hash as a unique key and a unique index on the paid order works the same way):
  #   find(hash)              -> { 'order_key' => String, 'done' => true/false, 'fulfilled' => true/false } or nil
  #   insert(hash, order_key) -> true, or false when the hash is already claimed by anyone
  #   take(hash, order_key)   -> true for exactly one caller per ORDER, ever (atomic): it records that this order
  #                              was paid by this hash and marks the claim done. False when the claim is already
  #                              done or the order was already paid by another hash. There is no lease: a second
  #                              success is never given, so an application that stopped after a success recovers
  #                              from the `repeat` answer (see README, "Settled once").
  #   order_hash(order_key)   -> the hash that paid this order, or nil
  #   mark_done(hash)         -> records that the application fulfilled the order (find answers 'fulfilled')
  #
  # FileClaimStore keeps the table in one PStore file. Every write runs inside a PStore read-write transaction,
  # which holds an exclusive flock on the file, so processes on one host that share the file cannot both insert or
  # both take. For several hosts, use a store backed by your database.
  class FileClaimStore
    def initialize(path)
      @store = PStore.new(path, true)
    end

    def find(hash)
      row = @store.transaction(true) { @store[key(hash)] }
      row && { 'order_key' => row['order_key'], 'done' => row['done'] ? true : false,
               'fulfilled' => row['fulfilled'] ? true : false }
    end

    def insert(hash, order_key)
      @store.transaction do
        next false if @store[key(hash)]

        @store[key(hash)] = { 'order_key' => order_key, 'done' => false, 'fulfilled' => false }
        true
      end
    end

    def take(hash, order_key)
      @store.transaction do
        row = @store[key(hash)]
        next false if row.nil? || row['order_key'] != order_key || row['done']
        next false if @store[order_slot(order_key)]

        @store[order_slot(order_key)] = key(hash)
        @store[key(hash)] = row.merge('done' => true)
        true
      end
    end

    def order_hash(order_key)
      @store.transaction(true) { @store[order_slot(order_key)] }
    end

    def mark_done(hash)
      @store.transaction do
        row = @store[key(hash)]
        @store[key(hash)] = row.merge('fulfilled' => true) if row && row['done']
      end
      nil
    end

    private

    def key(hash)
      raise ArgumentError, 'A block hash is 64 hex characters.' unless Verifier.block_hash?(hash)

      hash.strip.upcase
    end

    # Block hashes are 64 hex characters, so this prefix never meets one.
    def order_slot(order_key)
      raise ArgumentError, 'order_key must be a non-empty String' unless order_key.is_a?(String) && !order_key.empty?

      "order:#{order_key}"
    end
  end
end
