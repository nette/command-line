<?php declare(strict_types=1);

use Nette\CommandLine\{Attributes, ColorDepth, Command, Console, Runner, UsageException};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


// runs the program over consoles writing into memory, colored unless the line turns the colors off
/** @return array{int, string, string}  the exit code, what went to the output and what to the errors */
function runRunner(Command $program, array $argv, mixed ...$settings): array
{
	[$out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
	$code = (new Runner(
		$program,
		...$settings,
		out: new Console($out, ColorDepth::Ansi16),
		err: new Console($err, ColorDepth::Ansi16),
	))->run($argv);
	rewind($out);
	rewind($err);
	return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
}


function stripColors(string $text): string
{
	return (string) preg_replace('~\e\[[\d;]*m~', '', $text);
}


test('the handler of the command the line selects runs, and its exit code is returned', function () {
	$program = Command::from(#[Attributes\Command(name: 'tool')] fn(#[Attributes\Argument] string $file) => strlen($file));
	Assert::same([4, '', ''], runRunner($program, ['a.md']));
});


test('--help and -h print the help of the command the line selects, the title with the version above it', function () {
	$program = new Command('tool');
	$program->addCommand('check', 'Check the files', handler: fn() => 1)->addArgument('paths', repeatable: true);
	[$code, $out, $err] = runRunner($program, ['check', '--help'], title: 'Tool', version: '1.0');
	Assert::same(0, $code);
	Assert::same('', $err);
	Assert::match("Tool 1.0\n\nUsage: tool check [options] <paths>...\n\nCheck the files\n%A%", stripColors($out));
	Assert::match("Usage: tool [options]\n%A%-h, --help%A%", stripColors(runRunner(new Command('tool'), ['-h'])[1]));
});


test('--version prints the title with the version, a closure writing the title for the console it is written to', function () {
	$program = Command::from(#[Attributes\Command(name: 'tool')] fn() => 1);
	Assert::same([0, "tool 1.0\n", ''], runRunner($program, ['-V'], version: '1.0')); // the name of the program without a title
	Assert::same([0, "Tool 1.0\n", ''], runRunner($program, ['--version'], title: 'Tool', version: '1.0'));
	[$code, $out] = runRunner($program, ['--version'], title: fn(Console $console) => $console->color('red', 'Tool'), version: '1.0');
	Assert::same(0, $code);
	Assert::match("\e[%d%mTool\e[0m 1.0\n", $out);
});


test('a title without a version stands above the help and adds no flag', function () {
	$program = new Command('tool', handler: fn() => 0);
	Assert::match("Tool\n\nUsage: tool [options]\n%A%", stripColors(runRunner($program, ['--help'], title: 'Tool')[1]));
	Assert::same(2, runRunner($program, ['--version'], title: 'Tool')[0]);
});


test('a mistake of the command line is reported with the help of its command, by the exit code asked for', function () {
	$program = Command::from(#[Attributes\Command(name: 'tool')] fn(#[Attributes\Argument] string $file) => 0);
	[$code, $out, $err] = runRunner($program, ['--bogus', 'a']);
	Assert::same([2, ''], [$code, $out]);
	Assert::match("Error: Unknown option --bogus.\n\nUsage: tool [options] <file>\n%A%", stripColors($err));
	Assert::same(3, runRunner($program, [], usageExitCode: 3)[0]);

	$refusing = Command::from(#[Attributes\Command(name: 'tool')] fn(Command $command) => throw new UsageException('Refused.', $command));
	Assert::match("Error: Refused.\n\nUsage: tool [options]\n%A%", stripColors(runRunner($refusing, [])[2]));
	Assert::same(2, runRunner($refusing, [], errorExitCode: 1)[0]); // a usage error even where exceptions are reported
});


test('an empty line prints the help where asked, before the required arguments are demanded', function () {
	$program = Command::from(#[Attributes\Command(name: 'tool')] fn(#[Attributes\Argument] string $file) => 1);
	[$code, $out] = runRunner($program, [], helpWhenEmpty: true, title: 'Tool', version: '1.0');
	Assert::same(0, $code);
	Assert::match("Tool 1.0\n\nUsage: tool [options] <file>\n%A%", stripColors($out));
	Assert::same(1, runRunner($program, ['a'], helpWhenEmpty: true, version: '1.0')[0]);
});


test('--no-color turns the colors of both consoles off, even for a mistake of the line, and is there only where asked', function () {
	$program = Command::from(#[Attributes\Command(name: 'tool')] fn() => 0);
	[$code, $out] = runRunner($program, ['--no-color', '--help'], colorFlag: true);
	Assert::same([0, stripColors($out)], [$code, $out]);
	[$code, , $err] = runRunner($program, ['--no-color', '--bogus'], colorFlag: true);
	Assert::same([2, stripColors($err)], [$code, $err]);
	Assert::same(2, runRunner(Command::from(#[Attributes\Command(name: 'tool')] fn() => 0), ['--no-color'])[0]);
	Assert::notSame(
		stripColors(runRunner($program, ['--', '--no-color'], colorFlag: true)[2]),
		runRunner($program, ['--', '--no-color'], colorFlag: true)[2],
	);
});


test('--no-color of the program is answered by its alias too, and the consoles stay plain after the run', function () {
	$program = new Command('tool', handler: fn() => 0);
	$program->addFlag('--no-color', 'Plain output', alias: '-C');
	$out = new Console(fopen('php://memory', 'w+'), ColorDepth::Ansi16);
	$err = new Console(fopen('php://memory', 'w+'), ColorDepth::Ansi16);
	Assert::same(0, (new Runner($program, colorFlag: true, out: $out, err: $err))->run(['-C']));
	Assert::false($out->hasColors());
	Assert::false($err->hasColors());
});


test('the flags of the runner are listed with the options of the program, before its commands and texts', function () {
	$program = new Command('tool');
	$program->addOption('--config');
	$program->addCommand('check', handler: fn() => 0);
	$program->addText('See the manual.');
	Assert::match(
		"Usage: tool [options] [command]\n\nOptions:\n  --config <value>\n  -h, --help        Print this help\n\nCommands:\n  check\n\nSee the manual.\n",
		stripColors(runRunner($program, ['--help'])[1]),
	);
});


test('a flag the program has of its own is answered as it is, an alias it took is left out', function () {
	$program = new Command('tool', handler: fn() => 0);
	$program->addFlag('--help', 'Show the manual', standalone: true);
	$program->addOption('--host', alias: '-h');
	$program->addArgument('file');
	[$code, $out] = runRunner($program, ['--help'], version: '1.0');
	Assert::same(0, $code);
	Assert::match('%A%  --help %s%Show the manual%A%', stripColors($out));
	Assert::contains('-V, --version', stripColors($out));
});


test('an exception of the handler is reported by its message as it is where asked, an Error always passes', function () {
	$failing = Command::from(#[Attributes\Command(name: 'tool')] fn() => throw new RuntimeException('Disk is `full`.'));
	[$code, $out, $err] = runRunner($failing, [], errorExitCode: 1);
	Assert::same([1, '', "Error: Disk is `full`.\n"], [$code, $out, stripColors($err)]);
	Assert::exception(fn() => runRunner($failing, []), RuntimeException::class, 'Disk is `full`.');
	$silent = Command::from(#[Attributes\Command(name: 'tool')] fn() => throw new RuntimeException);
	Assert::same("Error: RuntimeException\n", stripColors(runRunner($silent, [], errorExitCode: 1)[2]));
	$anonymous = Command::from(#[Attributes\Command(name: 'tool')] fn() => throw new class extends RuntimeException {
	});
	Assert::same("Error: RuntimeException@anonymous\n", stripColors(runRunner($anonymous, [], errorExitCode: 1)[2]));
	$injecting = Command::from(#[Attributes\Command(name: 'tool')] fn() => throw new RuntimeException("File \e[2Ja\x07.md\n\tis missing."));
	Assert::same("Error: File [2Ja.md\n\tis missing.\n", runRunner($injecting, ['--no-color'], errorExitCode: 1, colorFlag: true)[2]);
	$broken = Command::from(#[Attributes\Command(name: 'tool')] fn() => throw new Error('Bug.'));
	Assert::exception(fn() => runRunner($broken, [], errorExitCode: 1), Error::class, 'Bug.');
});


test('what is wrong with the definition passes even where the exceptions of the handler are reported', function () {
	$group = new Command('tool');
	$group->addCommand('a');
	Assert::exception(fn() => runRunner($group, ['a'], errorExitCode: 1), LogicException::class, "Command 'a' has no handler to run.");

	$odd = new Command('tool', handler: fn() => 'done');
	Assert::exception(
		fn() => runRunner($odd, [], errorExitCode: 1),
		LogicException::class,
		'Handler %a% returned string; it returns an exit code, int or nothing.',
	);
});


final class FailingOptions
{
	public function __construct(
		#[Attributes\Flag]
		public ?bool $dry = null,
	) {
		throw new RuntimeException('Options failed.');
	}
}


test('what the constructor of an object of options throws passes, unlike the same from the handler', function () {
	$program = Command::from(#[Attributes\Command(name: 'tool')] fn(FailingOptions $options) => 0);
	Assert::exception(fn() => runRunner($program, [], errorExitCode: 1), RuntimeException::class, 'Options failed.');

	$failing = Command::from(#[Attributes\Command(name: 'tool')] fn() => throw new RuntimeException('Options failed.'));
	Assert::same(1, runRunner($failing, [], errorExitCode: 1)[0]);
});


test('an alias a command below the program uses is left out too', function () {
	$program = new Command('tool');
	$program->addCommand('deploy', handler: fn() => 0)->addOption('--host', alias: '-h');
	[$code, $out] = runRunner($program, ['--help']);
	Assert::same(0, $code);
	Assert::match('%A%  --help %s%Print this help%A%', stripColors($out));
	Assert::notContains('-h, --help', stripColors($out));
});


test('a name of a flag of the runner taken otherwise is refused', function () {
	$program = new Command('tool');
	$program->addCommand('a', handler: fn() => 0)->addFlag('--help', standalone: true);
	Assert::exception(
		fn() => new Runner($program),
		InvalidArgumentException::class,
		"Flag --help of the runner is taken by option --help of command 'a'.",
	);

	$program = new Command('tool', handler: fn() => 0);
	$program->addFlag('--assist', alias: '--help');
	Assert::exception(
		fn() => new Runner($program),
		InvalidArgumentException::class,
		'Flag --help of the runner is taken by option --assist of the program.',
	);

	$program = new Command('tool', handler: fn() => 0);
	$program->addFlag('--color', negatable: true);
	Assert::exception(
		fn() => new Runner($program, colorFlag: true),
		InvalidArgumentException::class,
		'Flag --no-color of the runner is taken by option --color of the program.',
	);
});


test('an option of the program that would not answer as the flag of the runner is refused', function () {
	$program = new Command('tool', handler: fn() => 0);
	$program->addFlag('--help');
	Assert::exception(
		fn() => new Runner($program),
		InvalidArgumentException::class,
		'Option --help of the program has to be a standalone flag, neither repeatable nor negatable and off by default, for the runner to answer it.',
	);

	$program = new Command('tool', handler: fn() => 0);
	$program->addOption('--version');
	Assert::exception(
		fn() => new Runner($program, version: '1.0'),
		InvalidArgumentException::class,
		'Option --version of the program has to be a standalone flag, neither repeatable nor negatable and off by default, for the runner to answer it.',
	);

	$program = new Command('tool', handler: fn() => 0);
	$program->addFlag('--no-color', standalone: true);
	Assert::exception(
		fn() => new Runner($program, colorFlag: true),
		InvalidArgumentException::class,
		'Option --no-color of the program has to be a flag, not a standalone one, neither repeatable nor negatable and off by default, for the runner to answer it.',
	);

	foreach ([['default' => true], ['repeatable' => true], ['negatable' => true]] as $setting) { // true at another time than when used
		$program = new Command('tool', handler: fn() => 0);
		$program->addFlag('--help', ...['standalone' => true, ...$setting]);
		Assert::exception(
			fn() => new Runner($program),
			InvalidArgumentException::class,
			'Option --help of the program has to be a standalone flag, neither repeatable nor negatable and off by default, for the runner to answer it.',
		);
	}

	$program = new Command('tool', handler: fn() => 0);
	$program->addFlag('--no-color', negatable: true);
	Assert::exception(
		fn() => new Runner($program, colorFlag: true),
		InvalidArgumentException::class,
		'Option --no-color of the program has to be a flag, not a standalone one, neither repeatable nor negatable and off by default, for the runner to answer it.',
	);
});


test('a flag of the program with its own description and alias is answered by both names', function () {
	$program = new Command('tool', handler: fn() => 7);
	$program->addFlag('--help', 'Vypíše tuto nápovědu', alias: '-n', standalone: true, default: false);
	$program->addArgument('file');
	[$code, $out] = runRunner($program, ['-n']);
	Assert::same(0, $code);
	Assert::match('%A%-n, --help%A%Vypíše tuto nápovědu%A%', stripColors($out));
	Assert::same(0, runRunner($program, ['--help'])[0]);
	Assert::same(7, runRunner($program, ['a.md'])[0]);
});


test('a standalone flag the runner does not answer is refused', function () {
	$program = new Command('tool', handler: fn() => 0);
	$program->addFlag('--list', standalone: true);
	Assert::exception(
		fn() => new Runner($program),
		InvalidArgumentException::class,
		'Flag --list of the program is standalone, which the runner cannot answer; it answers --help.',
	);

	$program = new Command('tool');
	$program->addCommand('a', handler: fn() => 0)->addFlag('--list', standalone: true);
	Assert::exception(
		fn() => new Runner($program, version: '1.0'),
		InvalidArgumentException::class,
		"Flag --list of command 'a' is standalone, which the runner cannot answer; it answers --help and --version.",
	);

	$program = new Command('tool', handler: fn() => 0);
	new Runner($program, version: '1.0');
	Assert::exception( // the --version of a runner given a version, under one given none
		fn() => new Runner($program),
		InvalidArgumentException::class,
		'Flag --version of the program is standalone, which the runner cannot answer; it answers --help.',
	);
});


test('a refused program stays as it was', function () {
	$program = new Command('tool');
	$program->addCommand('release', handler: fn() => 0)->addOption('--version');
	Assert::exception(fn() => new Runner($program, version: '1.0'), InvalidArgumentException::class);
	Assert::same([], $program->getOptions());
});


test('only the program is run', function () {
	$program = new Command('tool');
	$check = $program->addCommand('check');
	Assert::exception(fn() => new Runner($check), InvalidArgumentException::class, "The runner runs the program, not command 'check'.");
});
