<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

use Symfony\Component\Validator\Constraints as Assert;

require_once __DIR__ . '/CactiValidator.php';

/**
 * What CactiForm::submit() made of a submission.
 *
 * $error is null when every active field is valid. Otherwise it is
 *
 *  - invalid_request: at least one active field was refused; $messages says why.
 */
final readonly class CactiFormResult {
	/**
	 * @param string|null           $error    One of the codes above, or null.
	 * @param array<string, string> $messages The reason each refused field was refused, by field name. Translated, not escaped.
	 * @param array<string, string> $values   The valid values by field name. Not complete when $error is set.
	 */
	public function __construct(
		public ?string $error,
		public array $messages,
		public array $values
	) {
	}
}

/**
 * Immutable entry point for Cacti edit forms.
 *
 * The field schema intentionally remains compatible with draw_edit_form().
 * Core and plugins get a Cacti-owned contract while existing forms can
 * migrate incrementally without changing markup or theme integration.
 */
final class CactiForm {
	/** @var array<string, mixed> */
	private array $config = [];

	/** @var array<string, array<string, mixed>> */
	private array $fields;

	private Closure $renderer;
	private Closure $hydrator;

	/**
	 * @param array<string, array<string, mixed>> $fields
	 *
	 * @throws InvalidArgumentException For an invalid field definition or validation condition.
	 */
	public function __construct(array $fields, ?callable $renderer = null, ?callable $hydrator = null) {
		$this->fields = self::validateFields($fields);

		$this->renderer = Closure::fromCallable($renderer ?? static function (array $definition) : void {
			draw_edit_form($definition);
		});

		$this->hydrator = Closure::fromCallable($hydrator ?? static function (array $fields, array $values) : array {
			return inject_form_variables($fields, $values);
		});
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public function withValues(array $values) : self {
		$form         = clone $this;
		$form->fields = self::validateFields(($this->hydrator)($this->fields, $values));

		return $form;
	}

	public function withoutFormTag() : self {
		return $this->withConfig('no_form_tag', true);
	}

	public function postTo(string $action) : self {
		if ($action === '') {
			throw new InvalidArgumentException('A form action cannot be empty.');
		}

		return $this->withConfig('post_to', $action);
	}

	public function named(string $name) : self {
		if ($name === '') {
			throw new InvalidArgumentException('A form name cannot be empty.');
		}

		return $this->withConfig('form_name', $name);
	}

	public function multipart() : self {
		return $this->withConfig('enctype', 'multipart/form-data');
	}

	/**
	 * @return array{config: array<string, mixed>, fields: array<string, array<string, mixed>>}
	 */
	public function definition() : array {
		return [
			'config' => $this->config,
			'fields' => $this->fields,
		];
	}

	/**
	 * Validate only opted-in controls. A missing active checkbox means off.
	 * An inactive field has no entry at all. Values stay strings for sql_save().
	 *
	 * With no argument, use Cacti's request and retain a rejected submission
	 * for the named form's next render. An explicit array has no side effects.
	 *
	 * @param array<string, mixed>|null $input
	 */
	public function submit(?array $input = null) : CactiFormResult {
		$values = $messages = $invalid = $inactive = [];

		foreach ($this->fields as $name => $field) {
			if (!isset($field['validate'])) {
				continue;
			}

			foreach ($field['validate']['when'] ?? [] as $key => $allowed) {
				$selector = $input === null ? gnrv($key) : ($input[$key] ?? '');

				if ((!is_string($selector) && !is_int($selector)) || !in_array((string) $selector, $allowed, true)) {
					$inactive[] = $name;

					continue 2;
				}
			}

			$raw = $input === null ? gnrv($name) : ($input[$name] ?? '');

			if (!is_string($raw) && !is_int($raw)) {
				$messages[$name] = __('Enter a valid value.');
				$invalid[$name]  = '';

				continue;
			}

			$value   = (string) $raw;
			$message = self::validateValue($value, $field);

			if ($message !== null) {
				$messages[$name] = $message;
				$invalid[$name]  = mb_substr($value, 0, (int) ($field['max_length'] ?? 65535));
			} else {
				$values[$name] = $value;
			}
		}

		if ($input === null && isset($this->config['form_name']) && $messages) {
			$_SESSION[SESS_FIELD_VALUES]['_cacti_forms'][$this->config['form_name']] = [
				'input'    => $values + $invalid + $this->postedText($inactive),
				'messages' => $messages,
			];

			// The caller saves nothing, so keep the other fields too, as form_input_validate() does.
			$others = array_keys(array_filter($this->fields, static fn (array $field) : bool => !isset($field['validate'])
				&& empty($field['secret']) && !in_array($field['method'], ['textbox_password', 'privkey'], true)
				&& !in_array($field['type'] ?? '', ['password', 'password_confirm'], true)));

			$_SESSION[SESS_FIELD_VALUES] = $this->postedText($others) + $_SESSION[SESS_FIELD_VALUES];
		}

		return new CactiFormResult($messages ? 'invalid_request' : null, $messages, $values);
	}

	/**
	 * @param list<string> $names
	 *
	 * @return array<string, string> What was posted for these fields, as text no longer than each allows.
	 */
	private function postedText(array $names) : array {
		$text = [];

		foreach ($names as $name) {
			$value = isrv($name) ? gnrv($name) : null;

			if (is_string($value) || is_int($value)) {
				$text[$name] = mb_substr((string) $value, 0, (int) ($this->fields[$name]['max_length'] ?? 65535));
			}
		}

		return $text;
	}

	/**
	 * @param array<string, mixed> $field
	 *
	 * @return string|null Why the value is refused, or null.
	 */
	private static function validateValue(string $value, array $field) : ?string {
		$rules = $field['validate'];
		$type  = $rules['type'] ?? 'string';

		if (!empty($rules['required']) && trim($value) === '') {
			return __('This field is required.');
		}

		if ($value === '') {
			return null;
		}

		$limit = (int) ($field['max_length'] ?? 65535);

		if (strlen($value) > $limit && mb_strlen($value) > $limit) {
			return __('Enter at most %d characters.', $limit);
		}

		if ($field['method'] === 'checkbox' && $value !== 'on') {
			return __('Enter a valid value.');
		}

		if ($field['method'] === 'drop_array' && !isset($field['array'][$value])) {
			return __('Select a valid option.');
		}

		if ($type !== 'string') {
			$pattern = $type === 'integer' ? '/^-?[0-9]+$/D' : '/^-?[0-9]+(?:\.[0-9]+)?$/D';

			if (!CactiValidator::isValid($value, [new Assert\Regex(pattern: $pattern)]) || !is_finite((float) $value)) {
				return $type === 'integer' ? __('Enter a whole number.') : __('Enter a decimal number.');
			}

			if (isset($rules['scale']) && strlen(explode('.', $value, 2)[1] ?? '') > $rules['scale']) {
				return __('Enter at most %d decimal places.', $rules['scale']);
			}

			if (isset($rules['min']) && $value < $rules['min']) {
				return __('Enter a value of at least %s.', $rules['min']);
			}

			if (isset($rules['max']) && $value > $rules['max']) {
				return __('Enter a value of at most %s.', $rules['max']);
			}
		}

		return null;
	}

	public function render() : void {
		$definition = $this->definition();
		$name       = $this->config['form_name'] ?? '';

		if ($name !== '' && isset($_SESSION[SESS_FIELD_VALUES]['_cacti_forms'][$name])) {
			$failed = $_SESSION[SESS_FIELD_VALUES]['_cacti_forms'][$name];
			unset($_SESSION[SESS_FIELD_VALUES]['_cacti_forms'][$name]);

			foreach ($failed['input'] as $key => $value) {
				if (isset($this->fields[$key]['validate'])) {
					$definition['fields'][$key]['value']   = $value;
					$definition['fields'][$key]['default'] = '';
					$definition['fields'][$key]['error']   = $failed['messages'][$key] ?? null;

					if ($this->fields[$key]['method'] === 'drop_callback') {
						$definition['fields'][$key]['id'] = $value;
					}
				}
			}
		}

		foreach ($definition['fields'] as $key => $field) {
			if (isset($field['validate'])) {
				$definition['fields'][$key]['form_validation'] = [
					'required' => $field['validate']['required'] ?? false,
					'when'     => $field['validate']['when'] ?? [],
					'error'    => $field['error'] ?? null,
					'help'     => !empty($field['description']),
				];
			}
		}

		($this->renderer)($definition);
	}

	private function withConfig(string $name, mixed $value) : self {
		$form                = clone $this;
		$form->config[$name] = $value;

		return $form;
	}

	/**
	 * @param array<mixed> $fields
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function validateFields(array $fields) : array {
		foreach ($fields as $name => $field) {
			if (!is_string($name) || $name === '') {
				throw new InvalidArgumentException('Cacti form fields must have non-empty string names.');
			}

			if (!is_array($field) || !isset($field['method']) || !is_string($field['method']) || $field['method'] === '') {
				throw new InvalidArgumentException(sprintf("Cacti form field '%s' must define a method.", $name));
			}

			if (!isset($field['validate'])) {
				continue;
			}

			$rules = $field['validate'];

			if (!is_array($rules) || array_diff_key($rules, ['required' => true, 'type' => true, 'min' => true, 'max' => true, 'scale' => true, 'when' => true])
				|| !in_array($field['method'], ['textbox', 'textarea', 'checkbox', 'drop_array', 'drop_callback'], true)
				|| !empty($field['secret']) || in_array($field['type'] ?? '', ['password', 'password_confirm', 'masked'], true)
				|| !is_bool($rules['required'] ?? false) || !is_array($rules['when'] ?? [])
				|| !in_array($rules['type'] ?? 'string', ['string', 'integer', 'number'], true)
				|| (isset($rules['scale']) && (($rules['type'] ?? '') !== 'number' || !is_int($rules['scale']) || $rules['scale'] < 0))
				|| (isset($rules['min']) && !is_numeric($rules['min']))
				|| (isset($rules['max']) && !is_numeric($rules['max']))
				|| (isset($rules['min'], $rules['max']) && $rules['min'] > $rules['max'])
				|| ((isset($rules['min']) || isset($rules['max'])) && ($rules['type'] ?? 'string') === 'string')) {
				throw new InvalidArgumentException(sprintf("Invalid validation rules for '%s'.", $name));
			}

			// Conditions can only depend on unconditional controls, in any order.
			foreach ($rules['when'] ?? [] as $key => $allowed) {
				if (!isset($fields[$key]['validate']) || !empty($fields[$key]['validate']['when'])
					|| !is_array($allowed) || !array_is_list($allowed) || !$allowed || array_filter($allowed, 'is_string') !== $allowed) {
					throw new InvalidArgumentException(sprintf("Invalid condition for '%s'.", $name));
				}
			}
		}

		return $fields;
	}
}
