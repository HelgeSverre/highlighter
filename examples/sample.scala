package shop.orders

import scala.annotation.tailrec
import scala.collection.mutable

/** A line item in an order. */
case class Item(name: String, price: Double, qty: Int = 1)

sealed trait Status
object Status:
  case object Open extends Status
  case object Paid extends Status

enum Color:
  case Red, Green
  case Custom(rgb: Int)

trait Show[A]:
  extension (a: A) def show: String

given Show[Item] with
  extension (i: Item) def show: String = s"${i.name} x${i.qty}"

def render(using s: Show[Item])(items: List[Item]): String =
  items.map(_.show).mkString(", ")

/* Totals use Long cents.
   /* nested comment */ still a comment */
object Totals {
  val MaxItems = 10L
  val taxRate = 0.25f
  val mask = 0xFF
  val big = 1_000_000
  private val cache = mutable.Map[Symbol, Int]()
  val key = Symbol("total")
  val letter = 'x'
  val `type` = "backtick name"

  @tailrec
  def sum(items: List[Item], acc: Double = 0.0): Double = items match {
    case Nil => acc
    case head :: tail => sum(tail, acc + head.price * head.qty)
  }

  def describe(status: Status): String = status match
    case Status.Open => "open"
    case Status.Paid => "paid"

  def label(name: String, total: Double): String = {
    val plain = "Total for " + name
    val money = f"$$$total%.2f"
    val shown = s"$name owes ${total * (1 + taxRate)} kr"
    val path = raw"C:/temp/$name"
    val query = s"""
      |SELECT * FROM orders
      |WHERE customer = '$name' AND total > ${total}
      """.stripMargin
    val re = """\d+""".r
    val quoted = s"""say "$name""""
    if total > 100 then shown else plain
  }
}

@main def run(): Unit =
  val items = List(Item("tea", 4.5), Item("cake", 12.0, 2))
  println(Totals.label("Ola", Totals.sum(items)))
  println(render(items))
