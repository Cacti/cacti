if [[ -f tests/fixtures/Core/Boost/CachedImageAfterUpdate.php ]]; then
	run_probe Boost/CachedImageAfterUpdate.php boost-cached-image-after-update '{"1":1,"2":-1}' > /dev/null
fi
