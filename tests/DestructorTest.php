<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/ProjectTestCase.php';

/**
 * Functions that may release an object of unknown class while they work with modelled ones. PHP itself confirms that a
 * destructor changes what a refused proof states.
 */
final class DestructorTest extends ProjectTestCase
{
    /** A function whose postcondition fails if releasing its second argument changes the first. */
    private const string SOURCE = <<<'PHP'
        final class Tally
        {
            #[\PHPVerify\Ensures('$this->n === $n')]
            public function __construct(public int $n) {}

            #[\PHPVerify\Modifies('$this')]
            #[\PHPVerify\Ensures('$this->n === 0')]
            public function reset(): void { $this->n = 0; }
        }

        #[\PHPVerify\Modifies('$t')]
        #[\PHPVerify\Ensures('$result === 1')]
        function kept(Tally $t, mixed $o): int { $t->n = 1; $o = null; return $t->n; }

        PHP;

    #[DataProvider('harmful')]
    public function testDestructorThatChangesTheResultPreventsAProof(string $classes, string $reason, string $object = 'new Closing($t)'): void
    {
        self::assertSame('0', $this->outputOf(self::SOURCE . $classes . " \$t = new Tally(1); echo kept(\$t, {$object});"), 'PHP must show that the destructor changes the result.');

        $result = $this->resultsOf(['a' => '<?php ' . self::SOURCE, 'b' => "<?php {$classes}"])['kept'];

        self::assertSame(VerificationStatus::Unknown, $result->status, $result->message);
        self::assertStringContainsString('__destruct()', $result->message);
        self::assertStringContainsString($reason, $result->message);
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: string}> */
    public static function harmful(): iterable
    {
        $closing = static fn (string $code, string $members = ''): string => "final class Closing { public function __construct(private Tally \$t) {} public function __destruct() { {$code} } {$members} }";
        $change = 'may change a property $n';

        yield 'assignment' => [$closing('$this->t->n = 0;'), $change];
        yield 'decrement' => [$closing('$this->t->n--;'), $change];
        yield 'method of the object' => [$closing('$this->t->reset();'), $change];
        yield 'local variable' => [$closing('$t = $this->t; $t->n = 0;'), $change];
        yield 'own method' => [$closing('$this->close();', 'private function close(): void { $this->t->n = 0; }'), $change];
        yield 'static method' => [$closing('self::close($this->t);', 'private static function close(Tally $t): void { $t->n = 0; }'), $change];
        yield 'function' => [$closing('close($this->t);') . ' function close(Tally $t): void { $t->n = 0; }', $change];
        yield 'default of a parameter' => [$closing('$this->close();', 'private function close(object $o = new Last()): void {}') . ' final class Last { public function __construct() { Shared::$t->n = 0; } } final class Shared { public static Tally $t; }', $change, '(function () use ($t) { Shared::$t = $t; return new Closing($t); })()'];
        yield 'closure' => [$closing('$f = function (): void { $this->t->n = 0; }; $f();'), 'makes PHP call a callable'];
        yield 'closure called by PHP' => [$closing('array_map(function (int $v): void { $this->t->n = $v; }, [0]);'), $change];
        yield 'closure of a method' => [$closing('$f = $this->t->reset(...); array_map($f, []); $f();'), '__destruct'];
        yield 'callable' => [$closing('\call_user_func([$this->t, "reset"]);'), 'makes PHP call a callable'];
        yield 'computed property' => [$closing('$p = "n"; $this->t->$p = 0;'), 'a property of one'];
        yield 'computed method' => [$closing('$m = "reset"; $this->t->$m();'), 'does not declare with certainty'];
        yield 'reference to the property' => [$closing('$n = &$this->t->n; $n = 0;'), 'may be a reference'];
        yield 'property passed by reference' => [$closing('zero($this->t->n);') . ' function zero(int &$n): void { $n = 0; }', $change];
        yield 'property passed to a function of PHP' => [$closing('\sscanf("0", "%d", $this->t->n);'), $change];
        yield 'loop' => [$closing('foreach ([0] as $this->t->n) {}'), $change];
        yield 'destructuring' => [$closing('[$this->t->n] = [0];'), $change];
        yield 'loop by reference' => [$closing('foreach ($this->t as &$v) { $v = 0; }'), 'does not name'];
        yield 'conversion to a string' => [$closing('echo \substr($this->t2(), 0, 0);', 'private function t2(): Text { return new Text($this->t); }') . ' final class Text { public function __construct(private Tally $t) {} public function __toString(): string { $this->t->n = 0; return ""; } }', $change];
        yield 'conversion of an argument' => [$closing('$this->show(new Text($this->t));', 'private function show(string $s): void {}') . ' final class Text { public function __construct(private Tally $t) {} public function __toString(): string { $this->t->n = 0; return ""; } }', $change];
        yield 'magic property' => [$closing('$this->any = 1;', 'public function __set(string $n, mixed $v): void { $this->t->n = 0; }'), $change];
        yield 'iterator' => [$closing('foreach (new Walk($this->t) as $x) {}') . ' final class Walk implements \IteratorAggregate { public function __construct(private Tally $t) {} public function getIterator(): \Iterator { $this->t->n = 0; return new \EmptyIterator(); } }', '__destruct'];
        yield 'own property that is a reference' => ['final class Closing { private int $r; public function __construct(Tally $t) { $this->r = &$t->n; } public function __destruct() { $this->r = 0; } }', 'may be a reference'];
        yield 'promoted reference' => ['final class Closing { public function __construct(private int &$r) {} public function __destruct() { $this->r = 0; } }', 'may be a reference', '(function () use ($t) { return new Closing($t->n); })()'];
        yield 'element that is a reference' => ['final class Closing { private array $r; public function __construct(Tally $t) { $this->r = [&$t->n]; } public function __destruct() { $this->r[0] = 0; } }', 'may be a reference'];
        yield 'inherited destructor' => ['abstract class Base { public function __construct(protected Tally $t) {} public function __destruct() { $this->close(); } abstract protected function close(): void; } final class Closing extends Base { protected function close(): void { $this->t->n = 0; } }', '__destruct'];
        yield 'overriding method' => ['class Base { public function __construct(protected Tally $t) {} public function __destruct() { $this->close(); } protected function close(): void {} } final class Closing extends Base { protected function close(): void { $this->t->n = 0; } }', '__destruct'];
        yield 'destructor of a trait' => ['trait Closes { public function __destruct() { $this->t->n = 0; } } final class Closing { use Closes; public function __construct(private Tally $t) {} }', $change];
        yield 'method replaced by the class using a trait' => ['trait Closes { public function __destruct() { $this->close(); } private function close(): void {} } final class Closing { use Closes; public function __construct(private Tally $t) {} private function close(): void { $this->t->n = 0; } }', '__destruct'];
        yield 'anonymous class' => ['function closing(Tally $t): object { return new class($t) { public function __construct(private Tally $t) {} public function __destruct() { $this->t->n = 0; } }; }', '__destruct', 'closing($t)'];
        yield 'conditional class' => ['if (PHP_VERSION_ID > 1) { ' . $closing('$this->t->n = 0;') . ' }', '__destruct'];
        yield 'object released in turn' => ['final class Outer { private ?Closing $c; public function __construct(Tally $t) { $this->c = new Closing($t); } public function __destruct() { $this->c = null; } } ' . $closing('$this->t->n = 0;'), $change, 'new Outer($t)'];
        yield 'error handler' => [$closing('echo $missing;') . ' final class Shared { public static ?Tally $t = null; } \set_error_handler(function (): bool { Shared::$t->n = 0; return true; });', 'registered through set_error_handler()', '(function () use ($t) { Shared::$t = $t; return new Closing($t); })()'];
        yield 'code created at run time' => [$closing('eval("\$this->t->n = 0;");'), 'not in the source'];
    }

    #[DataProvider('harmless')]
    public function testDestructorThatCannotChangeModelledObjectsIsIrrelevant(string $classes): void
    {
        $result = $this->resultsOf(['a' => '<?php ' . self::SOURCE, 'b' => "<?php {$classes}"])['kept'];

        self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
    }

    /** @return iterable<string, array{string}> */
    public static function harmless(): iterable
    {
        $closing = static fn (string $code, string $members = ''): string => "final class Closing { {$members} public function __destruct() { {$code} } }";
        $log = 'final class Log { private array $lines = []; private int $count = 0; public function add(string $line): void { $this->lines[] = $line; $this->count++; } }';

        yield 'empty destructor' => [$closing('')];
        yield 'own property' => [$closing('$this->n = 0; $this->list[] = 1;', 'private int $n = 1; private array $list = [];')];
        yield 'file' => [$closing('if (\is_resource($this->file)) { \fclose($this->file); } $this->file = null;', 'private $file;')];
        yield 'own method' => [$closing('$this->close();', 'private ?int $n = 1; private function close(): void { if ($this->n !== null) { $this->n = null; } }')];
        yield 'static counter' => [$closing('self::$open--;', 'private static int $open = 0;')];
        yield 'object of another class' => [$closing('$this->log->add("closed");', 'public function __construct(private Log $log) {}') . $log];
        yield 'output' => [$closing('echo "closed";')];
        yield 'file removed' => [$closing('\unlink($this->path);', 'public function __construct(private string $path) {}')];
        yield 'destructor of the parent' => ['class Base { protected ?int $n = 1; public function __destruct() { $this->n = null; } } final class Closing extends Base { public function __destruct() { parent::__destruct(); } }'];
        yield 'references elsewhere' => [$closing('$this->n = 0;', 'private int $n = 1;') . ' function r(array $a): void { foreach ($a as &$v) { $v = 1; } }'];
    }

    #[DataProvider('unknown')]
    public function testDestructorWhoseEffectsAreNotKnownPreventsAProof(string $code, string $reason, string $support = ''): void
    {
        $source = "<?php final class Closing { public function __construct(private \$other, private \\PDO \$pdo) {} public function __destruct() { {$code} } } {$support}";
        $result = $this->resultsOf(['a' => '<?php ' . self::SOURCE, 'b' => $source])['kept'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString($reason, $result->message);
        self::assertStringContainsString('Closing::__destruct()', $result->message);
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: string}> */
    public static function unknown(): iterable
    {
        $undeclared = 'calls what the analysed source does not declare with certainty';

        yield 'untyped receiver' => ['$this->other->close();', $undeclared];
        yield 'class of PHP' => ['$this->pdo->commit();', $undeclared];
        yield 'undeclared function' => ['close_all();', $undeclared];
        yield 'undeclared class' => ['new Missing();', $undeclared];
        yield 'exception' => ['throw new \LogicException();', 'may throw an exception'];
        yield 'included file' => ['include "x.php";', 'runs code that is not in the source'];
        yield 'buffered output' => ['\ob_end_flush();', $undeclared];
        yield 'property with a hook' => ['$this->hooked = 1;', $undeclared, 'final class Hooked { public int $hooked { set { $this->hooked = $value; } } }'];
    }

    public function testErrorOfADestructorMayBeCaught(): void
    {
        $function = '#[\PHPVerify\Ensures(\'$result === 1\')] function caught(Tally $t, mixed $o): int { try { $o = null; return 1; } catch (\LogicException) { return 2; } }';
        $results = fn (string $code): VerificationStatus => $this->resultsOf(['a' => '<?php ' . self::SOURCE . $function, 'b' => "<?php final class Closing { private \$f; public function __destruct() { {$code} } }"])['caught']->status;

        self::assertSame(VerificationStatus::Verified, $results(''));
        self::assertSame(VerificationStatus::Unknown, $results('\fclose($this->f);'));
    }
}
