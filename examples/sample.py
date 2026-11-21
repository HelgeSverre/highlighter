#!/usr/bin/env python3
"""Inventory report: reads orders and prints totals per customer."""

from __future__ import annotations

import re
from dataclasses import dataclass, field
from pathlib import Path

TAX_RATE = 0.25
ORDER_LINE = re.compile(r"^(?P<customer>\w+);(?P<amount>\d+(\.\d+)?)$")


@dataclass
class Customer:
    name: str
    orders: list[float] = field(default_factory=list)

    @property
    def total(self) -> float:
        return sum(self.orders) * (1 + TAX_RATE)

    def __repr__(self) -> str:
        return f"Customer({self.name!r}, total={self.total:.2f})"


def parse(path: Path) -> dict[str, Customer]:
    customers: dict[str, Customer] = {}
    for number, line in enumerate(path.read_text().splitlines(), start=1):
        if not line or line.startswith("#"):
            continue  # blank lines and comments
        match = ORDER_LINE.match(line)
        if match is None:
            raise ValueError(f"line {number}: cannot parse {line!r}")
        name = match["customer"]
        customers.setdefault(name, Customer(name)).orders.append(float(match["amount"]))
    return customers


async def main() -> None:
    try:
        customers = parse(Path("orders.csv"))
    except (OSError, ValueError) as error:
        print('failed:', error)
        return
    ranked = sorted(customers.values(), key=lambda c: c.total, reverse=True)
    for rank, customer in enumerate(ranked[:10], 1):
        print(f"{rank:>2}. {customer.name:<12} {customer.total:10.2f}")
    assert all(c.total >= 0 for c in ranked), "totals are never negative"
    big = {c.name for c in ranked if c.total > 1_000 or len(c.orders) > 0x10}
    print(big or None, 3 + 4j, True)


if __name__ == "__main__":
    import asyncio

    asyncio.run(main())
