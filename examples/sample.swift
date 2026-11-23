import Foundation

/// A point on the plane.
struct Point: Equatable {
    var x: Double
    var y: Double

    static let origin = Point(x: 0, y: 0)

    func distance(to other: Point) -> Double {
        let dx = x - other.x, dy = y - other.y
        return (dx * dx + dy * dy).squareRoot()
    }
}

enum Shape {
    case circle(center: Point, radius: Double)
    case polygon([Point])

    var area: Double {
        switch self {
        case .circle(_, let radius):
            return Double.pi * radius * radius
        case .polygon(let points):
            guard points.count > 2 else { return 0 } // not a surface
            return shoelace(points)
        }
    }
}

private func shoelace(_ points: [Point]) -> Double {
    var sum = 0.0
    for (index, point) in points.enumerated() {
        let next = points[(index + 1) % points.count]
        sum += point.x * next.y - next.x * point.y
    }
    return abs(sum) / 2
}

@MainActor
final class Canvas {
    private(set) var shapes: [Shape] = []

    func add(_ shape: Shape) async throws {
        shapes.append(shape)
        let text = """
            \(shapes.count) shapes, last area: \(shape.area)
            """
        print(text, "done\n", 0xFF, 1_000)
    }
}
