import { useState } from 'react';

// A counter component.
export function Counter({ initial = 0, label = 'Count' }) {
  const [count, setCount] = useState(initial);

  const increment = () => setCount((value) => value + 1);

  return (
    <div className="counter">
      <span>{label}: {count}</span>
      <button type="button" onClick={increment}>
        +1
      </button>
    </div>
  );
}

export default Counter;
