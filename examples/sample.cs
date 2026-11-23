using System;
using System.Collections.Generic;
using System.Linq;

namespace Example.Billing;

/// <summary>An invoice with its lines.</summary>
public sealed record Invoice(string Number, DateOnly Issued)
{
    private readonly List<Line> _lines = new();

    public const decimal TaxRate = 0.25m;

    public IReadOnlyList<Line> Lines => _lines;

    public decimal Total => _lines.Sum(line => line.Amount) * (1 + TaxRate);

    public Invoice Add(string text, decimal amount, int quantity = 1)
    {
        if (string.IsNullOrWhiteSpace(text))
        {
            throw new ArgumentException("A line needs a description.", nameof(text));
        }
        _lines.Add(new Line(text, amount * quantity));
        return this;
    }
}

public readonly record struct Line(string Text, decimal Amount);

public static class Program
{
    public static async Task Main(string[] args)
    {
        var invoice = new Invoice("2026-0042", DateOnly.FromDateTime(DateTime.Today))
            .Add("Consulting", 950.00m, quantity: 3)
            .Add("Travel", 120.5m);

        foreach (var line in invoice.Lines.OrderByDescending(l => l.Amount))
        {
            Console.WriteLine($"{line.Text,-12} {line.Amount,10:F2}"); // one row per line
        }
        await Task.Delay(0x10);
        Console.WriteLine("Total:\t" + invoice.Total + (invoice.Total > 1_000 ? " (large)" : null));
    }
}
