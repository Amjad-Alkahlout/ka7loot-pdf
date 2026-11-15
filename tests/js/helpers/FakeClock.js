/**
 * Deterministic FakeClock for Node unit tests.
 * Manages virtual time and fires scheduled timer callbacks in chronological order.
 */

export class FakeClock {
  constructor(initialTime = 1000) {
    this.currentTime = initialTime;
    this.nextTimerId = 1;
    this.timers = new Map();
  }

  now() {
    return this.currentTime;
  }

  setTimeout(fn, delay = 0) {
    const id = this.nextTimerId++;
    const dueTime = this.currentTime + Math.max(0, delay);
    this.timers.set(id, {
      id,
      fn,
      dueTime,
      isInterval: false,
    });
    return id;
  }

  clearTimeout(id) {
    this.timers.delete(id);
  }

  setInterval(fn, interval = 0) {
    const id = this.nextTimerId++;
    const dueTime = this.currentTime + Math.max(0, interval);
    this.timers.set(id, {
      id,
      fn,
      dueTime,
      interval: Math.max(1, interval),
      isInterval: true,
    });
    return id;
  }

  clearInterval(id) {
    this.timers.delete(id);
  }

  async tick(ms = 0) {
    const targetTime = this.currentTime + Math.max(0, ms);
    let iterations = 0;
    const maxIterations = 5000;

    while (true) {
      if (++iterations > maxIterations) {
        throw new Error(`FakeClock: exceeded ${maxIterations} iterations in tick (possible infinite timer loop)`);
      }
      let earliest = null;
      for (const timer of this.timers.values()) {
        if (timer.dueTime <= targetTime) {
          if (!earliest || timer.dueTime < earliest.dueTime || (timer.dueTime === earliest.dueTime && timer.id < earliest.id)) {
            earliest = timer;
          }
        }
      }

      if (!earliest) {
        break;
      }

      this.currentTime = earliest.dueTime;

      if (earliest.isInterval) {
        earliest.dueTime += earliest.interval;
      } else {
        this.timers.delete(earliest.id);
      }

      try {
        const res = earliest.fn();
        if (res && typeof res.then === 'function') {
          await res;
        }
      } catch (err) {
        // preserve exception if relevant
      }

      // Allow any microtasks scheduled in timer callback to resolve
      await new Promise((r) => process.nextTick(r));
    }

    this.currentTime = targetTime;
    await new Promise((r) => process.nextTick(r));
  }
}
