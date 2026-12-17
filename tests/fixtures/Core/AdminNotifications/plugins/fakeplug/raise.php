<?php
/* a notification raised from a plugin's own file is attributed to that plugin */
function fakeplug_raise($id, $frequency) {
	return debounce_run_notification($id, $frequency);
}
