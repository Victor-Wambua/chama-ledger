// Error classes that mirror the PHP exceptions the services throw.
// Messages are copied from the PHP so the parity tests can compare them.

export class LedgerError extends Error {
  constructor(message) { super(message); this.name = 'LedgerException'; }
}
export class LoanRuleViolation extends Error {
  constructor(message) { super(message); this.name = 'LoanRuleViolation'; }
}
export class RotationError extends Error {
  constructor(message) { super(message); this.name = 'RotationException'; }
}
export class InvalidInput extends Error {
  constructor(message) { super(message); this.name = 'InvalidArgumentException'; }
}

export const isDomainError = (e) =>
  e instanceof LedgerError || e instanceof LoanRuleViolation || e instanceof RotationError || e instanceof InvalidInput;
