// A small ES module.
import { readFile } from 'node:fs/promises';

const GREETING = 'Hello';

export class Greeter {
  #name;

  constructor(name = 'world') {
    this.#name = name;
  }

  greet() {
    return `${GREETING}, ${this.#name}!`;
  }
}

/** Load names from a file and greet each one. */
export async function greetAll(path) {
  const contents = await readFile(path, 'utf8');
  return contents
    .split('\n')
    .filter((line) => line.length > 0)
    .map((name) => new Greeter(name).greet());
}

const n = 0xFF + 1_000 + 3.14e2;
console.log(new Greeter().greet(), n);
