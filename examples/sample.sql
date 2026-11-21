-- Monthly revenue per customer, with a running total.
CREATE TABLE customers (
    id          BIGINT PRIMARY KEY,
    email       VARCHAR(255) NOT NULL UNIQUE,
    name        TEXT,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE orders (
    id           BIGINT PRIMARY KEY,
    customer_id  BIGINT NOT NULL REFERENCES customers (id) ON DELETE CASCADE,
    total        DECIMAL(10, 2) NOT NULL CHECK (total >= 0),
    status       VARCHAR(20) DEFAULT 'pending',
    placed_at    DATE NOT NULL
);

CREATE INDEX orders_customer_idx ON orders (customer_id, placed_at);

INSERT INTO customers (id, email, name)
VALUES (1, 'ada@example.com', 'Ada'),
       (2, 'o''brien@example.com', NULL);

/* Paid orders only; refunds are stored as their own rows. */
WITH monthly AS (
    SELECT c.id,
           c.name,
           date_trunc('month', o.placed_at) AS month,
           SUM(o.total)                     AS revenue,
           COUNT(*)                         AS orders
    FROM customers c
    INNER JOIN orders o ON o.customer_id = c.id
    WHERE o.status IN ('paid', 'shipped')
      AND o.placed_at BETWEEN '2026-01-01' AND '2026-12-31'
    GROUP BY c.id, c.name, month
    HAVING SUM(o.total) > 100.50
)
SELECT name,
       month,
       revenue,
       ROUND(AVG(revenue) OVER (PARTITION BY id), 2) AS average,
       SUM(revenue) OVER (PARTITION BY id ORDER BY month) AS running_total,
       CASE WHEN orders >= 10 THEN 'frequent' ELSE 'occasional' END AS segment
FROM monthly
WHERE COALESCE(name, '') <> ''
ORDER BY month DESC, revenue DESC
LIMIT 50 OFFSET 0;

update orders set status = 'cancelled' where id = 42 and "status" = 'pending';
DELETE FROM orders WHERE placed_at < now() - 365;
