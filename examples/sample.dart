// A small Dart program.
import 'dart:math' as math;

/// A point in 2D space.
class Point {
  final double x;
  final double y;

  const Point(this.x, this.y);

  double distanceTo(Point other) {
    final dx = x - other.x;
    final dy = y - other.y;
    return math.sqrt(dx * dx + dy * dy);
  }

  @override
  String toString() => 'Point($x, $y)';
}

void main() {
  final points = <Point>[
    const Point(0, 0),
    const Point(3, 4),
  ];

  final distance = points.first.distanceTo(points.last);
  print('Distance: ${distance.toStringAsFixed(2)}');
}
