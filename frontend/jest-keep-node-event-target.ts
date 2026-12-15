// In a `@jest-environment node` spec EventTarget is Node's own, shared with every later spec in
// the worker: zone.js must not patch it, or the next spec fails at random.
if (typeof window === 'undefined') {
  Object.assign(globalThis, { __Zone_disable_EventTarget: true });
}
