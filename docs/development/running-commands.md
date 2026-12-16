# Running commands

`CactiProcess` (`lib/CactiProcess.php`) runs a program and waits for it to end. It starts the program directly, without a shell, so arguments need no escaping and cannot be read as shell syntax. Use it in new code instead of `exec()`, `shell_exec()` or `proc_open()`.

It requires Cacti develop and PHP 8.3 or later. Cacti does not load the file on every page: require it where it is used.

```php
require_once(CACTI_PATH_LIBRARY . '/CactiProcess.php');

$result = CactiProcess::run(['/usr/bin/fping', '-c', '1', $hostname], timeout: 5);

if ($result->error === null) {
	foreach ($result->lines() as $line) {
		print $line . PHP_EOL;
	}
} else {
	cacti_log("ERROR: fping $result->error with status $result->exit_code", false, 'MYPLUGIN');
}
```

## Options

| Argument | Default | Meaning |
|---|---|---|
| `$env` | none | More environment variables. `'NAME' => 'value'` sets one; a plain `'NAME'` passes on the value it has here. |
| `$timeout` | 60 | Seconds the command may run; `null` for no limit. |
| `$cwd` | current | The directory to run it in. |
| `$input` | empty | What it reads from its input stream. |
| `$merge_errors` | `false` | Put the error stream into `output`, like `2>&1`. |
| `$output_limit` | none | Keep only this many bytes from the end of each stream. Set it when a command can write a lot. |

The command does not inherit this process's environment, which can hold passwords. It gets `PATH`, `HOME`, `LANG`, `LC_ALL`, `TZ`, `TMPDIR` and the variables Windows programs need. Name anything else in `$env`. Pass a password there or in `$input`, not as an argument: other users can list arguments.

## The result

`run()` returns a `CactiProcessResult` with `error`, `exit_code`, `output` and `errors`. `lines()` gives the output as `exec()` does.

| Error | Meaning |
|---|---|
| `not_started` | The command was not found or could not be started, or ended with status 127, which shells use for the same thing. |
| `timed_out` | It ran past the time limit and was stopped. `exit_code` is 124. |
| `failed` | It ended with another status than 0. A signal gives 128 plus its number. |

`output` and `errors` hold what was written before the command ended, also after an error.

## What it does not do

- Pipelines, redirections, wildcards and `&` belong to the shell. Read the output in PHP instead, or keep the existing code.
- It does not start background jobs. Use `exec_background()`.
- It stops only the command itself at the time limit, not programs the command started.
- On Windows the output goes through temporary files, because PHP cannot poll a pipe there, and a command that never reads its `$input` can hold up the call past the time limit. `$output_limit` limits what the result holds, not the size of those files: set a `$timeout` that fits.
- It cannot read the exit status in a script that ignores or handles `SIGCHLD` itself: the system has then already collected it, and the result is `failed` with status -1. Start the command before changing that setting.
