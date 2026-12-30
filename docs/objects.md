# Objects

Objects are references: variables may name the same object, and every change is visible through all of them. Constructors, typed, promoted and `readonly` properties, visibility, methods, static methods, inheritance and `self` are supported.

```php
use PHPVerify\Ensures;
use PHPVerify\Invariant;
use PHPVerify\Modifies;
use PHPVerify\Requires;

#[Invariant('$this->balance >= 0')]
final class Account
{
    #[Requires('$balance >= 0')]
    #[Ensures('$this->balance === $balance')]
    public function __construct(private int $balance) {}

    #[Requires('$amount > 0 && $amount <= 1000000 && $this->balance <= 1000000')]
    #[Modifies('$this->balance')]
    #[Ensures('$this->balance === \PHPVerify\old($this->balance) + $amount')]
    public function deposit(int $amount): void
    {
        $this->balance += $amount;
    }
}
```

Without `#[Modifies]`, a declaration may change no object that existed before the call.

## Trust

A function assumes that the objects it receives are initialized and satisfy their invariants only when their class is *trusted*: its constructor, and every method that may write its properties, is verified.

Trust also ends where the analysed code may write private state from outside or bypass a constructor:

- `unserialize()` without a restrictive `allowed_classes`, `eval`, and fetching database rows into objects
- Reflection that writes properties or creates objects without their constructor
- `array_walk()`, `ArrayObject` and similar functions on objects
- Closures bound to another object, and callables the source does not name, when they can reach the object
- Exceptions passed to code outside the source, since they hold the arguments of calls

The message names the file and line. Declare precise types, use `\Closure` instead of `callable`, log `$e->getMessage()` instead of the exception, or exclude the file.

Code outside the run is assumed not to do any of this. Objects restored from sessions and caches are taken to be as they were stored.

## Invariants and transitions

`#[Invariant]` states what holds for every object. Constructors establish it, and methods must restore it when they return or throw. It may read private, protected and `readonly` properties of `$this` that hold no objects.

`#[Transition]` limits how one method call may change the object:

```php
#[Transition('\PHPVerify\old($this->status) !== \Status::Shipped || $this->status === \Status::Shipped')]
```

Every instance method must satisfy it, including private helpers. See [`order-workflow.php`](../examples/order-workflow.php) and [`ui-state.php`](../examples/ui-state.php).

## Queries

A contract may call an instance method that only computes a value:

```php
#[Ensures('$result === $this->balance')]
public function balance(): int
{
    return $this->balance;
}
```

The method must belong to a final class or enum, be verified, declare neither `#[Modifies]` nor `#[Throws]`, return a scalar or enum, and have a postcondition of the form `$result === expression`.

## Inheritance and interfaces

- An overriding method must honour the contract of the method it overrides: it may require less and ensure more. The same holds for methods of interfaces declared in the source.
- Objects of a class that is not `final` can be used when all its subclasses are known, or when unknown ones cannot affect the result. The [project search](usage.md#project-search) looks for them.
- Otherwise a method can still use its parameters, private properties, and private or final methods.

## Not supported

- Objects of classes with traits, property hooks, `__get()`, `__set()`, `__isset()`, `__unset()` or a destructor
- Values of interface types, `static::`, dynamic calls, `clone` and `instanceof`
- Writes to elements of array properties, such as `$this->items[] = $item`
- Reading public mutable properties of objects the function did not create
