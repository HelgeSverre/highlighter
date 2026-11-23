package com.example.inventory;

import java.util.ArrayList;
import java.util.List;
import java.util.Optional;

/** A stock of items with a fixed capacity. */
public final class Inventory<T extends Item> {
    private static final int MAX_ITEMS = 0x40;
    private final List<T> items = new ArrayList<>();

    public record Summary(String name, int count, double value) {}

    public boolean add(T item) {
        if (items.size() >= MAX_ITEMS || item == null) {
            return false; // full, or nothing to add
        }
        return items.add(item);
    }

    @Override
    public String toString() {
        var text = """
            Inventory of %d items
            worth %.2f in total\n""";
        return String.format(text, items.size(), total());
    }

    public Optional<T> find(String name) {
        return items.stream().filter(i -> i.name().equals(name)).findFirst();
    }

    private double total() {
        double sum = 0.0;
        for (T item : items) {
            sum += item.price() * 1.25f;
        }
        return sum;
    }

    /* Items are compared by name only. */
    public interface Item {
        String name();
        double price();
        char GRADE = 'A';
    }
}
