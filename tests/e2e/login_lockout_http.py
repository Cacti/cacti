"""Lock an account after repeated failures, unlock it after the wait, and end sessions on sign-out."""

import re
import time
import urllib.request

from disposable_http import Browser, installation


def attempt(origin, username, secret):
    """Sign in from a fresh browser and report whether the console opened."""
    browser = Browser(origin)
    page = browser.request('/index.php')
    token = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', page)[1]
    reply = browser.request('/index.php', {'action': 'login', 'login_username': username,
                                           'login_password': secret, '__csrf_magic': token})
    return browser.signed_in(), reply, browser


with installation() as (sql, origin, password, cli):
    cli('cli/copy_user.php', 'guest', 'operator')
    user = int(sql("SELECT id FROM user_auth WHERE username='operator'"))
    secret = password[::-1]
    hashed = cli('-r', 'print password_hash($argv[1], PASSWORD_DEFAULT);', '--', secret)
    sql(f"UPDATE user_auth SET password='{hashed}', enabled='on', must_change_password='', "
        f"password_change='', login_opts=1 WHERE id={user}")
    sql("REPLACE INTO settings (name,value) VALUES ('secpass_lockfailed','3'),('secpass_unlocktime','60')")

    for _ in range(3):
        # user_log keys its rows by the second, so a second failure in the
        # same second would not get a row of its own.
        time.sleep(1.1)
        signed_in, _, _ = attempt(origin, 'operator', 'wrong-' + secret)
        assert not signed_in, 'A wrong password opened the console'
    assert sql(f'SELECT CONCAT(`locked`, failed_attempts) FROM user_auth WHERE id={user}') == 'on3', \
        'Three failures did not lock the account'
    # Two code paths each log a failure; a row lands per path unless both fall
    # in the same second, so expect at least one row per attempt.
    assert int(sql("SELECT COUNT(*) FROM user_log WHERE username='operator' AND result=0")) >= 3, \
        'The failed sign-ins were not logged'

    signed_in, reply, _ = attempt(origin, 'operator', secret)
    assert not signed_in, 'The right password opened a locked account'
    assert 'locked' in reply, 'The sign-in page did not say the account is locked'

    # Once the unlock time has passed since the last failure, the right password works again.
    sql(f'UPDATE user_auth SET lastfail={int(time.time()) - 2 * 3600} WHERE id={user}')
    signed_in, _, browser = attempt(origin, 'operator', secret)
    assert signed_in, 'The account stayed locked after the unlock time'
    assert sql(f'SELECT CONCAT(`locked`, failed_attempts) FROM user_auth WHERE id={user}') == '0', \
        'Unlocking did not clear the failure count'

    # Signing out ends the session on the server, so a copy of its cookie opens nothing.
    jar = next(h.cookiejar for h in browser.opener.handlers if isinstance(h, urllib.request.HTTPCookieProcessor))
    cookies = '; '.join(f'{c.name}={c.value}' for c in jar)
    assert cookies, 'The signed-in browser holds no session cookie'
    browser.request('/logout.php')
    assert not browser.signed_in(), 'Signing out left the session open'
    replay = urllib.request.Request(origin + '/auth_profile.php', headers={'Cookie': cookies})
    with urllib.request.urlopen(replay, timeout=20) as response:
        assert re.search(r'''name=['"]login_password['"]''', response.read().decode()), \
            'The signed-out session cookie still works'

print('Locked, unlocked and signed out an account, and the old session cookie stopped working')
