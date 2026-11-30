<?php

error_reporting(0);

include(dirname(__FILE__) . '/../include/cli_check.php');

print sql_questions();

/**
 * sql_questions - read the Questions server status variable over Cacti's
 * existing database connection so no client process is spawned and database
 * credentials are never exposed on argv.
 *
 * @return string The Questions counter, or 'U' when it cannot be read
 */
function sql_questions() {
	global $local_db_cnn_id;

	$questions = db_fetch_row("SHOW GLOBAL STATUS LIKE 'Questions'", false, (is_object($local_db_cnn_id) ? $local_db_cnn_id : false));

	// Cacti expects 'U' on error, not empty string or 0.
	if (!isset($questions['Value']) || $questions['Value'] === '') {
		return 'U';
	}

	return (string) $questions['Value'];
}
