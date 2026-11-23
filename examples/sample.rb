# frozen_string_literal: true

require "json"

# A cart of line items with a tax-inclusive total.
module Shop
  TAX_RATE = 0.25

  class Cart
    include Enumerable

    attr_reader :items, :currency

    @@carts = 0

    def initialize(currency: :nok)
      @items = []
      @currency = currency
      @@carts += 1
    end

    def add(name, price, quantity = 1)
      raise ArgumentError, "price must be positive" unless price.positive?

      @items << { name: name, price: price, quantity: quantity }
      self
    end

    def each(&block) = @items.each(&block)

    def total
      sum { |item| item[:price] * item[:quantity] } * (1 + TAX_RATE)
    end

    def to_s
      lines = map { |item| "#{item[:quantity]} x #{item[:name]}\t#{item[:price]}" }
      "#{lines.join("\n")}\nTotal: #{format('%.2f', total)} #{currency.upcase}"
    end
  end
end

cart = Shop::Cart.new.add("pen", 2.5, 4).add("ink", 12)
puts cart if cart.total > 10 && cart.count >= 2
$stdout.puts JSON.generate(cart.items) unless cart.items.empty?
puts cart.items.select { |i| i[:name] =~ /^p/ }.size, 0xFF, 1_000

COLUMNS = %w[name price quantity].freeze
report = <<~TEXT
  #{COLUMNS.join("\t")}
  #{cart.count} lines, total #{format("%.2f", cart.total)}
TEXT
puts report, %i[draft sent paid].inspect
