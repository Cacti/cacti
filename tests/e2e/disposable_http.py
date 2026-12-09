"""Start Cacti with a disposable MariaDB schema, loopback HTTP and private sessions."""

from contextlib import ExitStack, contextmanager
from http.cookiejar import CookieJar
from pathlib import Path
import os
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.parse
import urllib.request


class Browser:
    def __init__(self, origin):
        self.origin = origin
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(CookieJar()))

    def request(self, path, fields=None):
        data = urllib.parse.urlencode(fields).encode() if fields is not None else None
        with self.opener.open(self.origin + path, data, timeout=20) as response:
            return response.read().decode()

    def login(self, username, password):
        page = self.request('/index.php')
        token = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', page)
        assert token, 'Login form is missing the session token'
        self.request('/index.php', {'action': 'login', 'login_username': username,
                                    'login_password': password, '__csrf_magic': token[1]})
        assert self.signed_in(), 'Login failed'

    def signed_in(self):
        # Any page asks for a password while the session is not signed in.
        return re.search(r'''name=['"]login_password['"]''', self.request('/auth_profile.php')) is None


@contextmanager
def installation():
    root = Path(__file__).resolve().parents[2]
    name = 'cacti-http-' + secrets.token_hex(6)
    local_port = os.getenv('CACTI_HTTP_TEST_DB_PORT')
    schema = 'cacti_http_' + secrets.token_hex(8)
    secret = os.environ['CACTI_HTTP_TEST_DB_PASSWORD'] if local_port else secrets.token_hex(16)
    password = secrets.token_urlsafe(15)
    env = dict(os.environ, MARIADB_ROOT_PASSWORD=secret, MYSQL_PWD=secret,
               CACTI_TEST_SCHEMA=schema, CACTI_TEST_PASSWORD=password)

    def run(*args, **options):
        return subprocess.run(args, check=True, env=env, **options)

    if local_port:
        command = ['mariadb', '--no-defaults', '--protocol=TCP', '-h127.0.0.1', '-P', str(int(local_port))]
    else:
        command = ['docker', 'exec', '-i', '-e', 'MYSQL_PWD', name, 'mariadb']

    def query(statement, database=None):
        args = [*command, '-uroot', '-N', '-B']
        if database:
            args.append(database)
        return run(*args, input=statement, text=True, stdout=subprocess.PIPE).stdout.strip()

    def sql(statement):
        return query(statement, schema)

    with ExitStack() as stack:
        tmp = Path(stack.enter_context(tempfile.TemporaryDirectory(prefix='cacti-http-')))
        if local_port:
            env['CACTI_TEST_DB_PORT'] = local_port
        else:
            run('docker', 'run', '--rm', '-d', '--name', name, '--tmpfs', '/var/lib/mysql',
                '-p', '127.0.0.1::3306', '-e', 'MARIADB_ROOT_PASSWORD',
                'mariadb:11.8', stdout=subprocess.DEVNULL)
            stack.callback(run, 'docker', 'stop', name, stdout=subprocess.DEVNULL)
            for _ in range(120):
                if subprocess.run(['docker', 'exec', name, 'healthcheck.sh', '--connect', '--innodb_initialized'],
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0:
                    break
                time.sleep(0.5)
            else:
                raise RuntimeError('MariaDB health check timed out')
            env['CACTI_TEST_DB_PORT'] = run('docker', 'port', name, '3306', capture_output=True,
                                            text=True).stdout.strip().rsplit(':', 1)[1]
        query(f'CREATE DATABASE {schema} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
        stack.callback(query, f'DROP DATABASE {schema}')
        sql((root / 'cacti.sql').read_text())
        # The stock schema ships an enabled discovery network (192.168.1.0/24);
        # a poller run in a test must not scan whatever network the host is on.
        sql("UPDATE automation_networks SET enabled=''")
        app = tmp / 'app'
        shutil.copytree(root, app, ignore=shutil.ignore_patterns(
            '.git', 'config.php', 'node_modules', 'vendor', 'cache', 'log', 'rra', '__pycache__'))
        # Runtime packages belong to this checkout's locked Composer installation.
        (app / 'include/vendor').symlink_to(root / 'include/vendor', target_is_directory=True)
        for folder in ('log', 'rra', 'cache'):
            (app / folder).mkdir(exist_ok=True)
        (tmp / 'sessions').mkdir()
        (app / 'include/config.php').write_text("""<?php
$database_type = 'mysql';
$database_hostname = '127.0.0.1';
$database_default = getenv('CACTI_TEST_SCHEMA');
$database_username = 'root';
$database_password = getenv('MYSQL_PWD');
$database_port = (int) getenv('CACTI_TEST_DB_PORT');
$url_path = '/';
$poller_id = 1;
""")
        version = run('php', '-r', "require 'include/global_constants.php'; "
                      "print defined('CACTI_DEV_VERSION') ? CACTI_DEV_VERSION : trim(file_get_contents('include/cacti_version'));",
                      cwd=app, text=True, stdout=subprocess.PIPE).stdout.strip()
        assert re.fullmatch(r'[0-9.-]+', version), 'Invalid Cacti version'
        hashed = run('php', '-r', "print password_hash(getenv('CACTI_TEST_PASSWORD'), PASSWORD_DEFAULT);",
                     capture_output=True, text=True).stdout
        sql(f"UPDATE version SET cacti='{version}'; UPDATE user_auth SET password='{hashed}', "
            "must_change_password='', login_opts=2 WHERE id=1; REPLACE INTO settings (name,value) "
            "VALUES ('install_complete','1'),('auth_method','1'),('guest_user','0'),('install_step','1');")
        with socket.socket() as listener:
            listener.bind(('127.0.0.1', 0))
            port = listener.getsockname()[1]
        server = subprocess.Popen(['php', '-d', 'session.save_path=' + str(tmp / 'sessions'),
                                   '-d', 'display_errors=0', '-S', f'127.0.0.1:{port}', '-t', str(app)],
                                  env=env, cwd=app, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        stack.callback(server.wait, 10)
        stack.callback(server.terminate)
        for _ in range(100):
            if server.poll() is not None:
                raise RuntimeError('PHP server exited')
            try:
                with socket.create_connection(('127.0.0.1', port), timeout=0.2):
                    break
            except OSError:
                time.sleep(0.1)
        else:
            raise RuntimeError('PHP server did not start')
        def cli(*arguments, cwd=app):
            # cwd lets a test run another Cacti tree against the same database.
            return run('php', '-d', 'display_errors=0', *arguments, cwd=cwd, text=True, stdout=subprocess.PIPE).stdout

        yield sql, f'http://127.0.0.1:{port}', password, cli
