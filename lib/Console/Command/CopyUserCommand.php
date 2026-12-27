<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Console\Command;

use Cacti\Console\CactiBootstrap;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/copy_user.php (user:copy).
 */
final class CopyUserCommand extends VersionedCommand {
	protected const VERSION_FORMAT   = 'Cacti Copy User Utility, Version %s, %s';
	protected const VERSION_FALLBACK = 'unknown';

	#[\Override]
	public function spec(): CommandSpec {
		return new CommandSpec(
			'user:copy',
			Text::__('Copy a local Cacti user and its settings to a new user.'),
			aliases: ['copy_user'],
			parameters: [
				new Setting('full-name', Text::__('The full name to set.'), 'NAME', '', ['f', 'F']),
				new Setting('email', Text::__('The email address to set.'), 'EMAIL', '', ['e', 'E']),
				new Setting('locked', Text::__('Whether the new user should be locked (yes/no or on/off).'), 'BOOL', '', ['l', 'L']),
				new Setting('salt', Text::__('Prefix for the initial password. Without -p the user cannot sign in until a password is set.'), 'SALT', '', ['p', 'P']),
				new Setting('require-change', Text::__('Whether new password must be changed (yes/no or on/off).'), 'BOOL', '', ['r', 'R']),
				new Setting('tfa-secret', Text::__('The secret to use for TFA.'), 'SECRET', '', ['t', 'T']),
				CommandOptions::version(),
				new Positional('template_user', Text::__('The template username to copy.'), required: false),
				new Positional('new_user', Text::__('The new username to create.'), required: false),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		$template_user = (string) $in->positional('template_user');
		$new_user      = (string) $in->positional('new_user');

		if ($template_user === '' || $new_user === '') {
			$out->fail('You must provide both <template_user> and <new_user>.');

			return 1;
		}
		$data          = ['tfa_enabled' => '', 'tfa_secret' => ''];

		$fullName = (string) $in->setting('full-name');

		if ($in->given('full-name')) {
			if ($fullName === '') {
				$out->fail("Value for 'Full Name' cannot be blank");

				return 1;
			}

			$data['full_name'] = $fullName;
		}

		$email = (string) $in->setting('email');

		if ($in->given('email')) {
			if ($email === '') {
				$out->fail("Value for 'Email' cannot be blank");

				return 1;
			}

			$data['email_address'] = $email;
		}

		$locked = (string) $in->setting('locked');

		if ($in->given('locked')) {
			$parsed = self::parseBoolean($locked);

			if ($parsed === null) {
				$out->fail("Value for 'Locked' must be yes/no or on/off");

				return 1;
			}

			$data['locked'] = $parsed;
		}

		$requireChange = (string) $in->setting('require-change');

		if ($in->given('require-change')) {
			$parsed = self::parseBoolean($requireChange);

			if ($parsed === null) {
				$out->fail("Value for 'Require Change' must be yes/no or on/off");

				return 1;
			}

			$data['must_change_password'] = $parsed;
		}

		$tfaSecret = (string) $in->setting('tfa-secret');

		if ($in->given('tfa-secret')) {
			if ($tfaSecret === '') {
				$out->fail("Value for 'Two-Factor Secret' cannot be blank");

				return 1;
			}

			$data['tfa_enabled'] = 'on';
			$data['tfa_secret']  = $tfaSecret;
		}

		CactiBootstrap::bootCli($root);

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$salt = (string) $in->setting('salt');

		if ($salt !== '') {
			$data['password'] = compat_password_hash($salt . '_' . $new_user, PASSWORD_DEFAULT);
		}

		$out->line('Template User..: ' . $template_user);
		$out->line('New User.......: ' . $new_user);

		$user_auth = db_fetch_row_prepared('SELECT * FROM user_auth WHERE username = ? AND realm = 0', [$template_user]);

		if (!is_array($user_auth) || !cacti_sizeof($user_auth)) {
			$out->fail('Template user does not exist!');

			return 1;
		}

		$extraCount = count($data) - (isset($data['password']) ? 3 : 2);
		$out->line('Copying User...: ' . $extraCount . ' extra option(s)');
		// the prefix makes up the initial password, so say only whether one was set
		$out->line('Initial password: ' . ($salt !== '' ? 'set' : 'not set, set a password before the user signs in'));

		if (user_copy($template_user, $new_user, 0, 0, false, $data) === false) {
			$out->fail('User not copied!');

			return 1;
		}

		$created = db_fetch_row_prepared('SELECT * FROM user_auth WHERE username = ? AND realm = 0', [$new_user]);

		if (!is_array($created) || !cacti_sizeof($created)) {
			$out->fail('User missing!');

			return 1;
		}

		$out->result('User copied successfully');

		return 0;
	}

	/**
	 * A user_auth checkbox column holds 'on' or ''.
	 */
	private static function parseBoolean(string $value): ?string {
		return match (strtolower($value)) {
			'on', 'yes' => 'on',
			'off', 'no' => '',
			default     => null,
		};
	}
}
