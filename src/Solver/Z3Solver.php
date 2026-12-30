<?php

declare(strict_types=1);

namespace PHPVerify\Solver;

use PHPVerify\Analysis\Smt\SmtBuilder;
use RuntimeException;

/**
 * Solver backed by the Z3 executable, run in SMT-LIB2 mode with a timeout.
 */
readonly class Z3Solver implements Solver
{
    /** Script asking which Z3 this is. */
    private const string VERSION = "(get-info :name)\n(get-info :version)\n";

    /** Exit code of a child process that could not execute the command. */
    private const int NOT_STARTED = 127;

    /** Answers of a working Z3 that did not decide a query in time. */
    private const array UNDECIDED = ['unknown', 'timeout'];

    /** Whole output for an answered query whose values Z3 then refused with an error, which sets the exit code. */
    private const string WITHOUT_MODEL = '/\A(sat|unsat|unknown|timeout)\R\(error "line \d+ column \d+: [^"]*(?:model is not available|canceled|timeout)[^"]*"\)\z/';

    /**
     * @param string $binary Z3 executable name or path.
     * @param int $timeoutSeconds Per-query timeout within the bounds of minimumTimeout() and maximumTimeout().
     * @param AnswerStore $answers Keeps decided answers between runs once a directory is opened.
     * @throws \InvalidArgumentException When the timeout is out of bounds.
     */
    public function __construct(
        private string $binary = 'z3',
        private int $timeoutSeconds = 10,
        private AnswerStore $answers = new AnswerStore(),
    ) {
        if ($timeoutSeconds < $this->minimumTimeout() || $timeoutSeconds > $this->maximumTimeout()) {
            throw new \InvalidArgumentException(
                "Solver timeout must be between {$this->minimumTimeout()} and {$this->maximumTimeout()} seconds.",
            );
        }
    }

    /**
     * Returns the smallest accepted timeout.
     *
     * @return int Seconds.
     */
    protected function minimumTimeout(): int
    {
        return 1;
    }

    /**
     * Returns the largest accepted timeout.
     *
     * @return int Seconds.
     */
    protected function maximumTimeout(): int
    {
        return 60;
    }

    /**
     * Returns the command line used to start Z3.
     *
     * @return list<string> Executable and arguments.
     */
    protected function command(): array
    {
        return [$this->binary, '-in', '-smt2', '-T:' . ($this->timeoutSeconds + 1)];
    }

    /**
     * Tells whether the executable can be started.
     *
     * @return bool False when it does not exist or cannot be executed.
     */
    public function starts(): bool
    {
        try {
            $this->run('');
        } catch (SolverStartException) {
            return false;
        } catch (RuntimeException) {
        }

        return true;
    }

    /** @inheritDoc */
    public function check(array $variables, string $formula): SolverResult
    {
        try {
            return SmtBuilder::isExampled($formula) ? $this->decideByExamples($variables, $formula) : $this->decide($this->script($variables, $formula), $variables);
        } catch (RuntimeException $exception) {
            return new SolverResult(SolverStatus::Unknown, diagnostic: $exception->getMessage(), failed: true);
        }
    }

    /**
     * Decides a formula that offers stronger conditions for finding examples, which only a satisfiable answer may use.
     *
     * @param array<string, string> $variables Constant name mapped to its SMT sort.
     * @param string $formula Boolean SMT term to check.
     * @return SolverResult Answer about the formula itself.
     * @throws RuntimeException When Z3 fails.
     */
    private function decideByExamples(array $variables, string $formula): SolverResult
    {
        $first = $this->decide($this->script($variables, $formula, false, $this->minimumTimeout()), $variables);
        if ($first->status !== SolverStatus::Unknown || $first->failed) {
            return $first;
        }
        $example = $this->decide($this->script($variables, $formula, true), $variables);
        if ($example->status === SolverStatus::Satisfiable || $this->timeoutSeconds === $this->minimumTimeout()) {
            return $example->status === SolverStatus::Satisfiable ? $example : $first;
        }

        return $this->decide($this->script($variables, $formula), $variables);
    }

    /**
     * Builds the SMT-LIB2 script that declares the constants and checks the formula.
     *
     * @param array<string, string> $variables Constant name mapped to its SMT sort.
     * @param string $formula Boolean SMT term to check.
     * @param bool $examples Whether to use the stronger conditions the formula offers for finding examples.
     * @param int|null $seconds Timeout; null for that of the solver.
     * @return string SMT-LIB2 script ending with check-sat.
     */
    protected function script(array $variables, string $formula, bool $examples = false, ?int $seconds = null): string
    {
        $declarations = array_map(
            fn (string $name, string $sort): string => "(declare-const $name $sort)\n",
            array_keys($variables),
            $variables,
        );

        $script = implode('', $declarations) . "(assert $formula)\n(check-sat)\n";

        return "(set-option :produce-models true)\n"
            . '(set-option :timeout ' . (($seconds ?? $this->timeoutSeconds) * 1000) . ")\n"
            . implode('', array_map(static fn (string $declaration): string => "{$declaration}\n", SmtBuilder::preamble($script, $examples)))
            . $script;
    }

    /**
     * Runs the script, asking for the values of the declared constants in the same process, and interprets the answer.
     *
     * The state of all objects is left out: it is no value of the program, and Z3 may never finish writing it.
     *
     * @param string $script SMT-LIB2 script ending with check-sat.
     * @param array<string, string> $variables Declared constants, used for the counterexample.
     * @return SolverResult Status, with a counterexample when satisfiable.
     * @throws RuntimeException When Z3 fails.
     */
    private function decide(string $script, array $variables): SolverResult
    {
        $written = array_filter($variables, static fn (string $sort): bool => !str_starts_with($sort, '(Array '));
        $query = $written === [] ? '' : '(get-value (' . implode(' ', array_keys($written)) . "))\n";
        $question = $this->answers->isOpen() ? $this->answers->identify(implode(' ', $this->command()), fn (): string => $this->run(self::VERSION)) . "\n{$script}{$query}" : null;
        $known = $question === null ? null : $this->answers->find($question);
        $result = $known === null ? null : $this->interpreted($known, $query !== '');
        if ($result !== null && self::isKept($result)) {
            return $result;
        }
        $output = $this->run($script . $query);
        $result = $this->interpreted($output, $query !== '');
        if ($question !== null && self::isKept($result)) {
            $this->answers->keep($question, $output);
        }

        return $result;
    }

    /**
     * Tells whether an answer may be kept and used again: only a decided one that lacks nothing.
     *
     * @param SolverResult $result Result.
     * @return bool False for failures, undecided queries and missing models.
     */
    private static function isKept(SolverResult $result): bool
    {
        return !$result->failed && $result->status !== SolverStatus::Unknown && $result->diagnostic === null;
    }

    /**
     * Interprets what Z3 wrote, now or in an earlier run.
     *
     * @param string $output Whole output.
     * @param bool $hasModel Whether the values of constants were asked for.
     * @return SolverResult Status, with a counterexample when satisfiable.
     */
    private function interpreted(string $output, bool $hasModel): SolverResult
    {
        [$answer, $rest] = [...explode("\n", $output, 2), ''];
        $answered = $rest === '' || preg_match(self::WITHOUT_MODEL, $output) === 1;

        return match (true) {
            $hasModel && $answer === SolverStatus::Satisfiable->value => $this->counterexample($rest),
            $answered && in_array($answer, [SolverStatus::Satisfiable->value, SolverStatus::Unsatisfiable->value], true) => new SolverResult(SolverStatus::from($answer)),
            default => new SolverResult(SolverStatus::Unknown, diagnostic: $answered ? $answer : $output, failed: !$answered || !in_array($answer, self::UNDECIDED, true)),
        };
    }

    /**
     * Reads the values Z3 wrote after answering that the query is satisfiable.
     *
     * @param string $model Output after the answer.
     * @return SolverResult Satisfiable result with the model, or a diagnostic when unavailable or cut off by the timeout.
     */
    private function counterexample(string $model): SolverResult
    {
        return str_starts_with($model, '((') && str_ends_with($model, '))')
            ? new SolverResult(SolverStatus::Satisfiable, $model)
            : new SolverResult(SolverStatus::Satisfiable, diagnostic: 'Counterexample model unavailable.', failed: !$this->isCutOff($model));
    }

    /**
     * Tells whether a missing model is explained by the timeout, which a working Z3 may reach while writing it.
     *
     * @param string $output What Z3 reported instead of the model.
     * @return bool False when Z3 failed.
     */
    private function isCutOff(string $output): bool
    {
        return preg_match('/\b(?:unknown|timeout|canceled)\b/', $output) === 1;
    }

    /**
     * Runs one SMT-LIB2 script through Z3 using temporary files for all standard streams.
     *
     * @param string $script SMT-LIB2 input.
     * @return string Trimmed standard output.
     * @throws RuntimeException When streams cannot be prepared, Z3 cannot start or Z3 reports an error.
     */
    private function run(string $script): string
    {
        $streams = [];
        try {
            foreach (['input', 'output', 'error'] as $ignored) {
                $streams[] = $this->temporaryStream();
            }
            $this->writeInput($streams[0], $script);

            return $this->execute(...$streams);
        } finally {
            foreach ($streams as $stream) {
                fclose($stream);
            }
        }
    }

    /**
     * Opens a temporary read/write stream.
     *
     * @return mixed Stream resource; PHP has no native resource type.
     * @throws RuntimeException When no temporary file can be created.
     */
    private function temporaryStream(): mixed
    {
        return tmpfile() ?: throw new RuntimeException('Cannot allocate solver streams.');
    }

    /**
     * Writes the script to the input stream and rewinds it for reading.
     *
     * @param mixed $input Input stream resource.
     * @param string $script SMT-LIB2 input.
     * @throws RuntimeException When the script cannot be written.
     */
    private function writeInput(mixed $input, string $script): void
    {
        if (fwrite($input, $script) !== strlen($script) || !rewind($input)) {
            throw new RuntimeException('Cannot write solver input.');
        }
    }

    /**
     * Starts Z3 on the prepared streams and waits for it to finish.
     *
     * @param mixed $input Input stream resource.
     * @param mixed $output Output stream resource.
     * @param mixed $error Error stream resource.
     * @return string Trimmed standard output.
     * @throws RuntimeException When Z3 cannot start, writes to standard error or exits with an error other than a refused model.
     */
    private function execute(mixed $input, mixed $output, mixed $error): string
    {
        $process = @proc_open($this->command(), [$input, $output, $error], $pipes);
        $exitCode = is_resource($process) ? proc_close($process) : self::NOT_STARTED;
        if ($exitCode === self::NOT_STARTED) {
            throw new SolverStartException('Cannot start Z3.');
        }

        $stdout = $this->contents($output);
        $stderr = $this->contents($error);
        if ($stderr !== '' || ($exitCode !== 0 && preg_match(self::WITHOUT_MODEL, $stdout) !== 1)) {
            throw new RuntimeException('Z3 failed: ' . ($stderr !== '' ? $stderr : $stdout));
        }

        return $stdout;
    }

    /**
     * Reads a stream from its beginning.
     *
     * @param mixed $stream Stream resource.
     * @return string Trimmed contents.
     */
    private function contents(mixed $stream): string
    {
        rewind($stream);

        return trim((string) stream_get_contents($stream));
    }
}
