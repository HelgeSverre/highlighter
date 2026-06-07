<?php

declare(strict_types=1);

namespace App\Geometry;

use App\Contracts\Shape;
use Attribute;

#[Attribute]
final readonly class Circle implements Shape
{
    public function __construct(
        public float $radius = 1.0,
    ) {}

    // The area of the circle.
    public function area(): float
    {
        return M_PI * ($this->radius ** 2);
    }

    /**
     * Scale the circle, returning a new instance.
     */
    public function scaledBy(float $factor): self
    {
        return new self($this->radius * $factor);
    }
}

$circle = new Circle(radius: 2.5);
$message = "Area is {$circle->area()}";
echo $message, PHP_EOL;
