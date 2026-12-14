# dispatch: auth_profile.php include/global.php include/global_session.php include/themes/midwinter/index.php include/themes/midwinter/update_hash.php lib/boost.php lib/functions.php
theme_name_files='^(auth_profile\.php|include/(global|global_session)\.php|include/themes/.*index\.php|include/themes/midwinter/update_hash\.php|lib/(boost|functions)\.php|tests/fixtures/Core/ThemeNameHardening\.php)'
run_php_probe tests/fixtures/Core/ThemeNameHardening.php "$theme_name_files"
run_php_probe tests/fixtures/Core/ThemeNameHardening.php "$theme_name_files" web-guard
