<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\CommandLine;

use Nette\CommandLine\Parameters\{Flag, Option};


/**
 * Runs the program in the process: answers --help and --version, reports a mistake of the command line with the help
 * of the command it concerns and runs the handler of the command the line selects, returning the exit code.
 */
final readonly class Runner
{
	private Console $out;
	private Console $err;


	/**
	 * Adds to the program the flags the runner answers: --help, --version where a version is given, --no-color where
	 * asked for. A flag of that name the program has is answered as it is; a name taken otherwise is refused, as is
	 * a standalone flag the runner does not answer, a taken alias left out.
	 */
	public function __construct(
		private Command $program,
		/**
		 * @var string|(\Closure(Console): string)|null the name printed above the help and by --version, the one
		 * of the program unless given; a closure is given the console it is written to, so that it is colored as
		 * that console is
		 */
		private string|\Closure|null $title = null,
		/** @var ?string adds --version, which prints the title with the version, as the help does above itself */
		private ?string $version = null,
		/** @var bool adds --no-color, which turns the colors of both consoles off */
		private bool $colorFlag = false,
		/** @var bool a command line without any token prints the help instead of running the program */
		private bool $helpWhenEmpty = false,
		/** @var int the exit code of a mistake of the command line */
		private int $usageExitCode = 2,
		/**
		 * @var ?int an exception the handler throws is reported by its message with this exit code; null
		 * lets it pass, and an Error, which is a bug, passes always
		 */
		private ?int $errorExitCode = null,
		?Console $out = null,
		?Console $err = null,
	) {
		if ($program->getParent() !== null) {
			throw new \InvalidArgumentException("The runner runs the program, not command '{$program->getFullName()}'.");
		}

		$this->out = $out ?? new Console;
		$this->err = $err ?? new Console(STDERR);
		$flags = [['name' => '--help', 'description' => 'Print this help', 'alias' => '-h', 'standalone' => true]];
		if ($version !== null) {
			$flags[] = ['name' => '--version', 'description' => 'Print the name and the version', 'alias' => '-V', 'standalone' => true];
		}

		if ($colorFlag) {
			$flags[] = ['name' => '--no-color', 'description' => 'Print plain output without colors'];
		}

		// all is checked before any flag is added, so that a refused program stays as it was
		$missing = array_filter($flags, fn(array $flag) => !self::checkOwnFlag($program, $flag['name'], $flag['standalone'] ?? false));
		$answered = array_column(array_filter($flags, fn(array $flag) => $flag['standalone'] ?? false), 'name');
		foreach (self::listOptions($program) as $option) {
			if ($option instanceof Flag && $option->standalone && !in_array($option->name, $answered, true)) {
				throw new \InvalidArgumentException(
					"Flag $option->name of " . lcfirst($option->command->getLabel())
					. ' is standalone, which the runner cannot answer; it answers ' . implode(' and ', $answered) . '.',
				);
			}
		}

		foreach ($missing as $flag) {
			if (isset($flag['alias']) && self::findOption($program, $flag['alias']) !== null) {
				unset($flag['alias']);
			}

			$program->moveBeforeCommands($program->addFlag(...$flag));
		}
	}


	/**
	 * Runs the command line, the one of the running process unless given, and returns the exit code.
	 * @param  ?list<string>  $argv  the tokens without the name of the program
	 */
	public function run(?array $argv = null): int
	{
		$argv ??= array_values(array_map(strval(...), array_slice((array) ($_SERVER['argv'] ?? []), 1)));
		$end = array_search('--', $argv, strict: true);
		// read before the line is parsed, so that a mistake of the line is reported without colors too
		if ($this->colorFlag && in_array('--no-color', $end === false ? $argv : array_slice($argv, 0, $end), true)) {
			$this->disableColors();
		}

		if ($this->helpWhenEmpty && $argv === []) { // before parsing, which would demand the required arguments
			$this->printHelp($this->program);
			return 0;
		}

		try {
			$args = (new Parser)->parse($this->program, $argv);
			if ($this->colorFlag && $args->get('--no-color') === true) { // given by an alias of the program's own flag
				$this->disableColors();
			}

			if ($args->get('--help') === true) {
				$this->printHelp($args->command);
				return 0;
			} elseif ($this->version !== null && $args->get('--version') === true) {
				$this->out->writeLine($this->formatTitle());
				return 0;
			}

			return $args->runReporting($this->reportException(...));

		} catch (UsageException $e) {
			(new HelpRenderer($this->err))->renderError($e);
			return $this->usageExitCode;
		}
	}


	/** @throws \Exception */
	private function reportException(\Exception $e): int // dresscode:ignore mistakes.exceptionWhereThrowableBelongs -- an Error is a bug, not a failure to report
	{
		if ($this->errorExitCode === null || $e instanceof UsageException) {
			throw $e;
		}

		// the message may hold what came from outside, so no control character but a line break and a tab gets to the terminal
		$message = (string) preg_replace('#[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]#', '', $e->getMessage());
		$this->err->writeLine($this->err->color('red', 'Error:') . ' ' . ($message === '' ? get_debug_type($e) : $message));
		return $this->errorExitCode;
	}


	private function printHelp(Command $command): void
	{
		if ($this->title !== null || $this->version !== null) {
			$this->out->writeLine($this->formatTitle() . "\n");
		}

		(new HelpRenderer($this->out))->render($command);
	}


	private function formatTitle(): string
	{
		$title = $this->title instanceof \Closure
			? ($this->title)($this->out)
			: $this->title ?? HelpRenderer::resolveProgramName($this->program);
		return $this->version === null ? $title : "$title $this->version";
	}


	private function disableColors(): void
	{
		$this->out->setColorDepth(ColorDepth::None);
		$this->err->setColorDepth(ColorDepth::None);
	}


	/**
	 * Whether the program has the flag of its own for the runner to answer. Refuses one that would not answer as the
	 * runner's does, which is true when used and at no other time, and the name taken as an alias, as a negation or by
	 * a command, where the runner cannot add it.
	 */
	private static function checkOwnFlag(Command $program, string $name, bool $standalone): bool
	{
		$option = self::findOption($program, $name);
		if ($option === null) {
			return false;
		} elseif ($option->command !== $program || $option->name !== $name) {
			throw new \InvalidArgumentException("Flag $name of the runner is taken by option $option->name of " . lcfirst($option->command->getLabel()) . '.');
		} elseif (
			!$option instanceof Flag
			|| $option->standalone !== $standalone
			|| $option->repeatable
			|| $option->negatable
			|| ($option->default ?? false) !== false
		) {
			throw new \InvalidArgumentException(
				"Option $name of the program has to be a " . ($standalone ? 'standalone flag' : 'flag, not a standalone one')
				. ', neither repeatable nor negatable and off by default, for the runner to answer it.',
			);
		}

		return true;
	}


	/** Finds the option of the command or of a command below it that is used by the name. */
	private static function findOption(Command $command, string $name): Flag|Option|null
	{
		foreach (self::listOptions($command) as $option) {
			if ($option->hasName($name)) {
				return $option;
			}
		}

		return null;
	}


	/**
	 * The options of the command and of the commands below it.
	 * @return \Generator<int, Flag|Option>
	 */
	private static function listOptions(Command $command): \Generator
	{
		yield from $command->getOptions();
		foreach ($command->getCommands() as $subcommand) {
			yield from self::listOptions($subcommand);
		}
	}
}
