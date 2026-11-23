defmodule Shop.Orders do
  @moduledoc """
  Totals and receipts for an order.

  Amounts are in cents, so #{1_000} is ten kroner.
  """

  alias Shop.{Order, Item}
  require Logger

  @tax_rate 0.25
  @currencies [:nok, :usd, eur: 1]
  @type t :: %Order{id: integer(), items: [Item.t()]}

  @doc "Returns the total of `order` with tax."
  @spec total(Order.t()) :: float()
  def total(%Order{items: items}) when is_list(items) do
    items
    |> Enum.reject(&(&1.qty == 0))
    |> Enum.map(&price/1)
    |> Enum.sum()
    |> apply_tax()
  end

  defp apply_tax(amount), do: amount * (1 + @tax_rate)

  defp price(%Item{price: price, qty: qty}), do: price * qty

  def parse(<<"ORD-", rest::binary>>), do: {:ok, String.to_integer(rest)}
  def parse(_), do: {:error, :bad_id}

  def receipt(order, opts \\ []) do
    pattern = ~r/^ORD-(\d+)$/i
    words = ~w[total tax shipping]a
    raw = ~S(no #{interpolation} here\n)
    label = "order #{order.id}: #{format(total(order))}\t"
    flags = 0xFF + 0b1010 + 1_000_000 + 1.5e-3

    case Keyword.get(opts, :mode, :plain) do
      :plain -> {:ok, label}
      :debug ->
        Logger.debug(fn -> inspect({pattern, words, raw, flags}) end)
        {:ok, ?a}
      other -> raise ArgumentError, "unknown mode: #{inspect(other)}"
    end
  end

  defp format(amount), do: :erlang.float_to_binary(amount, decimals: 2)
end
