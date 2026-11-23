package com.example.orders

import kotlin.math.round

/** An order line; the total includes tax. */
data class Line(val name: String, val price: Double, val quantity: Int = 1) {
    val total: Double
        get() = round(price * quantity * (1 + TAX_RATE) * 100) / 100
}

const val TAX_RATE = 0.25

sealed interface Result<out T>
data class Ok<T>(val value: T) : Result<T>
object Empty : Result<Nothing>

@JvmInline
value class OrderId(val raw: Long)

fun summarize(lines: List<Line>): Result<String> {
    if (lines.isEmpty()) return Empty
    val largest = lines.maxByOrNull { it.total } ?: return Empty
    val text = """
        |${lines.size} lines, largest: ${largest.name}
        |total: ${lines.sumOf { it.total }}
    """.trimMargin()
    return Ok("summary:\n$text")
}

suspend fun main() {
    val lines = listOf(Line("pen", 2.5, 4), Line(name = "ink", price = 12.0))
    when (val result = summarize(lines)) {
        is Ok -> println(result.value)
        Empty -> println("nothing to show") // no lines
    }
    for ((index, line) in lines.withIndex()) {
        println("${index + 1}. ${line.name}\t${line.total}")
    }
    val id = OrderId(0xFFL)
    check(id.raw > 0) { "ids are positive" }
}
