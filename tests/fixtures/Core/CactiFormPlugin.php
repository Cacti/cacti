<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

// Example extension for docs/development/forms.md.
function example_form_fields(array $form) : array {
	if ($form['name'] === 'probe') {
		$form['fields']['retries'] = [
			'method'        => 'textbox',
			'friendly_name' => __('Retries', 'example'),
			'description'   => __('Retry count for active probes.', 'example'),
			'value'         => '|arg1:retries|',
			'max_length'    => 2,
			'validate'      => ['type' => 'integer', 'min' => 0, 'max' => 10, 'required' => true, 'when' => ['enabled' => ['on']]],
		];
	}

	return $form;
}
