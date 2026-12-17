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

use Cacti\Clock\Clock;

/**
 * Display dates only. Database values, API payloads and RRDtool expressions
 * have their own formats. The site pattern is needed before Composer loads.
 */
final class CactiDate {
	private const DATES = [
		GD_MO_D_Y => 'm-d-Y',
		GD_MN_D_Y => 'M-d-Y',
		GD_D_MO_Y => 'd-m-Y',
		GD_D_MN_Y => 'd-M-Y',
		GD_Y_MO_D => 'Y-m-d',
		GD_Y_MN_D => 'Y-M-d',
	];

	private const SEPARATORS = [GDC_HYPHEN => '-', GDC_SLASH => '/', GDC_DOT => '.'];

	/**
	 * Return a PHP format string. Use Cacti's existing settings caches so
	 * changes in the same request are visible and CLI never looks up a viewer.
	 */
	public static function pattern(bool $user = false, bool $withTime = true) : string {
		$order = read_config_option('default_date_format');
		// Bootstrap defines CACTI_DATE_TIME_FORMAT before global_settings.php loads.
		$separator = read_config_option('default_datechar') ?? GDC_HYPHEN;

		if ($user && CACTI_WEB && isset($_SESSION[SESS_USER_ID])) {
			$order     = read_user_setting('default_date_format', $order);
			$separator = read_user_setting('default_datechar', $separator);
		}

		$order     = is_int($order) || is_string($order) ? $order : GD_Y_MO_D;
		$separator = is_int($separator) || is_string($separator) ? $separator : GDC_SLASH;
		$date      = self::DATES[$order] ?? self::DATES[GD_Y_MO_D];
		$char      = self::SEPARATORS[$separator] ?? '/';

		return str_replace('-', $char, $date) . ($withTime ? ' H:i:s' : '');
	}

	/** Format a timestamp in an explicit zone without changing PHP or process settings. */
	public static function display(int $timestamp, string $pattern, DateTimeZone $zone, ?string $locale = null, ?string $domain = null) : string {
		$locale = $locale ?? $GLOBALS['cacti_locale'] ?? 'en-US';
		$native = ($domain === null && ($locale === 'en-US' || $locale === '' ||
			strlen($locale) >= INTL_MAX_LOCALE_LEN || str_contains($locale, "\0"))) || strpbrk($pattern, 'DlMF') === false;

		if ($native && $zone->getName() === date_default_timezone_get()) {
			return date($pattern, $timestamp);
		}

		$date = (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone);

		if ($native) {
			return $date->format($pattern);
		}

		// Keep PHP syntax for literals and numeric fields. ICU supplies only
		// names, so a translated name can never become another format token.
		$names = ['D' => 'EEE', 'l' => 'EEEE', 'M' => 'MMM', 'F' => 'MMMM'];
		// Only retain one locale's 12 months and 7 weekdays in each width.
		static $cachedLocale = null, $labels = [];

		if ($cachedLocale !== $locale) {
			$cachedLocale = $locale;
			$labels       = [];
		}

		$parts = preg_split('/(\\\\.|[DlMF])/s', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

		if ($parts === false) {
			return $date->format($pattern);
		}

		$output = '';

		foreach ($parts as $part) {
			if (!isset($names[$part])) {
				$output .= $date->format($part);
			} elseif ($domain !== null) {
				// __date() accepts plugin gettext domains and translated patterns.
				$output .= __($date->format($part), $domain);
			} else {
				$key = $part . $date->format($part);

				if (!isset($labels[$key])) {
					// ICU may not recognize PHP zone abbreviations. Give it the
					// same local calendar fields in UTC for name lookup only.
					$wall         = new DateTimeImmutable('@' . ($timestamp + $date->getOffset()));
					$labels[$key] = IntlDateFormatter::formatObject($wall, $names[$part], $locale) ?: $date->format($part);
				}

				$output .= $labels[$key];
			}
		}

		return $output;
	}
}

/** Current Unix second, including when Cacti's clock is overridden. */
function cacti_now() : int {
	return Clock::get()->now()->getTimestamp();
}

/**
 * Explicit zones take precedence. A browser reports minutes east of UTC,
 * which identify a fixed offset only. Use an IANA name for historical DST.
 */
function cacti_timezone(DateTimeZone|string|null $timezone = null, bool $user = true) : DateTimeZone {
	if ($timezone instanceof DateTimeZone) {
		return $timezone;
	}

	if ($timezone === null && $user && CACTI_WEB && isset($_COOKIE['CactiTimeZone']) && cacti_browser_zone_enabled()) {
		$minutes = filter_var($_COOKIE['CactiTimeZone'], FILTER_VALIDATE_INT);

		if ($minutes !== false && abs($minutes) <= 840) {
			$timezone = sprintf('%s%02d:%02d', $minutes < 0 ? '-' : '+', intdiv(abs($minutes), 60), abs($minutes) % 60);
		}
	}

	if ($timezone === null && CACTI_WEB && !empty($_SESSION[SESS_PHP_TZ])) {
		// Bootstrap may already have applied the viewer's offset to PHP.
		$timezone = $_SESSION[SESS_PHP_TZ];
	}

	static $lastZone = null;
	$timezone        = $timezone ?? date_default_timezone_get();

	if ($lastZone === null || $lastZone->getName() !== $timezone) {
		$lastZone = new DateTimeZone($timezone);
	}

	return $lastZone;
}

/**
 * Format a Unix second using short (date), medium (date and time), long
 * (weekday, full month and time), or a custom PHP date pattern.
 */
function cacti_date_format(int $timestamp, string $format = 'medium', DateTimeZone|string|null $timezone = null, ?string $locale = null, bool $user = true) : string {
	if ($format === 'short') {
		$pattern = CactiDate::pattern($user, false);
	} elseif ($format === 'medium') {
		$pattern = CactiDate::pattern($user);
	} elseif ($format === 'long') {
		$pattern = 'l, ' . strtr(CactiDate::pattern($user), ['m' => 'F', 'M' => 'F', '-' => ' ', '/' => ' ', '.' => ' ']);
	} else {
		$pattern = $format;
	}

	return CactiDate::display($timestamp, $pattern, cacti_timezone($timezone, $user), $locale);
}

/**
 * Display the date for a Unix second, including epoch zero.
 * Pass an explicit zone to override the viewer or site zone. Set $user
 * to false for site preferences in a web request.
 *
 * @throws DateInvalidTimeZoneException For an invalid explicit timezone name.
 */
function cacti_date(int $timestamp, DateTimeZone|string|null $timezone = null, bool $user = true) : string {
	return cacti_date_format($timestamp, 'short', $timezone, user: $user);
}

/**
 * Display the 24-hour time including seconds for a Unix second, including epoch zero.
 * Pass an explicit zone to override the viewer or site zone. Set $user
 * to false for site preferences in a web request.
 *
 * @throws DateInvalidTimeZoneException For an invalid explicit timezone name.
 */
function cacti_time(int $timestamp, DateTimeZone|string|null $timezone = null, bool $user = true) : string {
	return cacti_date_format($timestamp, 'H:i:s', $timezone, user: $user);
}

/**
 * Display the date and time for a Unix second, including epoch zero.
 * Pass an explicit zone to override the viewer or site zone. Set $user
 * to false for site preferences in a web request.
 *
 * @throws DateInvalidTimeZoneException For an invalid explicit timezone name.
 */
function cacti_datetime(int $timestamp, DateTimeZone|string|null $timezone = null, bool $user = true) : string {
	return cacti_date_format($timestamp, 'medium', $timezone, user: $user);
}

/** Compact elapsed time using the existing uptime notation. */
function cacti_duration(int $seconds) : string {
	return $seconds <= 0 ? '0s' : get_daysfromtime($seconds, true);
}

/**
 * Localized elapsed or remaining time between two Unix seconds.
 * Omit $now to use the Cacti clock. Equal timestamps use the past label.
 */
function cacti_time_ago(int $timestamp, ?int $now = null) : string {
	$elapsed = ($now ?? cacti_now()) - $timestamp;

	return $elapsed < 0 ? __('in %s', cacti_duration(-$elapsed)) : __('%s ago', cacti_duration($elapsed));
}
