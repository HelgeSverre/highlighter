// A TypeScript module.
interface Point {
  readonly x: number;
  readonly y: number;
}

type Shape = 'circle' | 'square';

export class Vector implements Point {
  constructor(
    public readonly x: number,
    public readonly y: number,
  ) {}

  add(other: Point): Vector {
    return new Vector(this.x + other.x, this.y + other.y);
  }

  get length(): number {
    return Math.hypot(this.x, this.y);
  }
}

function describe<T extends Point>(point: T): string {
  return `(${point.x}, ${point.y})`;
}

const origin: Point = { x: 0, y: 0 };
const kind: Shape = 'circle';
console.log(kind, describe(new Vector(3, 4).add(origin)));
