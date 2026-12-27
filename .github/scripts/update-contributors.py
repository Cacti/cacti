#!/usr/bin/env python3
"""Refresh .all-contributorsrc and the README contributors table.

This is a best-effort daily heuristic, not a re-run of the manual audit that
seeded .all-contributorsrc. Known limitations:

- GitHub says which login each commit email belongs to. Commits from an email
  that no account claims are matched by comparing the author name/email with
  the contributor's stored "login"/"name" fields and FOUNDER_ALIASES below.
- Badges are only ever added. A badge that a person should not have has to be
  removed from .all-contributorsrc by hand, and comes back on the next run if
  the rules below still award it.
- People credited in about.php come first, in its groups, and everyone else
  follows. Each group is sorted by activity_score().
- "review" badges come from the most recently updated merged PRs only (see
  REVIEW_PR_PAGES below), not full repo history, to keep the GraphQL query
  cheap enough to run daily.
"""

from __future__ import annotations

import json
import math
import os
import re
import subprocess
from collections import Counter
from datetime import date, datetime, timedelta, timezone
from pathlib import Path

REPO = os.environ.get("GITHUB_REPOSITORY") or "Cacti/cacti"
CONTRIBUTORSRC = Path(".all-contributorsrc")
README = Path("README.md")
ABOUT = Path("about.php")

# eb59dd520f, "Initial revision" by Ian Berry.
FIRST_COMMIT = date(2002, 5, 18)
HISTORY_START = "<!-- HISTORY:START - Updated by .github/scripts/update-contributors.py -->"
HISTORY_END = "<!-- HISTORY:END -->"
GROWTH_START = "<!-- GROWTH:START - Updated by .github/scripts/update-contributors.py -->"
GROWTH_END = "<!-- GROWTH:END -->"
GROWTH_YEARS = 3

# about.php headings, in the order their members are listed in the README.
ABOUT_GROUPS = ["Emeritus Members", "Active Developers", "Honorable Mentions"]

REVIEW_PR_PAGES = 5
REVIEW_PR_PAGE_SIZE = 50

# Commits per GraphQL query when asking GitHub who owns an author email.
LOGIN_BATCH = 100

# Commits or pull requests listed per new badge in the pull request body.
EVIDENCE_LIMIT = 3

# login (lowercased) and avatar_url substrings that should never be
# recorded as human contributors.
BOT_LOGINS = {"dependabot[bot]", "weblate", "copilot-pull-request-reviewer", "github-advanced-security"}
BOT_AVATAR_MARKERS = ("githubusercontent.com/in/",)

# Ordered so the rendered badge list always reads the same way as the
# hand-built table already in README.md.
BADGE_ORDER = [
    "code",
    "security",
    "doc",
    "infra",
    "translation",
    "test",
    "design",
    "maintenance",
    "review",
    "bug",
    "ideas",
    "projectManagement",
    "question",
]

EMOJI = {
    "code": ("\U0001f4bb", "Code"),
    "security": ("\U0001f6e1️", "Security"),
    "doc": ("\U0001f4d6", "Documentation"),
    "infra": ("\U0001f687", "Infrastructure"),
    "translation": ("\U0001f30d", "Translation"),
    "test": ("⚠️", "Tests"),
    "design": ("\U0001f3a8", "Design"),
    "maintenance": ("\U0001f6a7", "Maintenance"),
    "review": ("\U0001f440", "Reviewed Pull Requests"),
    "bug": ("\U0001f41b", "Bug reports"),
    "ideas": ("\U0001f914", "Ideas, Planning, & Feedback"),
    "projectManagement": ("\U0001f4c6", "Project Management"),
    "question": ("\U0001f4ac", "Answering Questions"),
}

# path prefix -> badge, checked against every file touched by a commit.
PATH_BADGES = [
    # Catalogs only: a code change that touches a message regenerates cacti.pot.
    (re.compile(r"^locales/.*\.(po|mo)$"), "translation"),
    (re.compile(r"^tests/"), "test"),
    (re.compile(r"^images/"), "design"),
    (re.compile(r"^(\.github/|docker/|Dockerfile|docker-compose)"), "infra"),
    (re.compile(r"^(composer\.json|phpstan|rector\.php|\.php-cs-fixer\.php|\.pre-commit-config\.yaml)"), "maintenance"),
    # docs/audit_schema.sql changes with every schema change, like a changelog.
    (re.compile(r"^docs/(?!CHANGELOG)(?!.*\.sql$)"), "doc"),
    (re.compile(r"^(?!(.*/)?CHANGELOG\.md$).*\.md$"), "doc"),
]

# "security" alone also matches SNMPv3 security levels and CI job names, so it
# counts only as a commit type, as the scope of a code change, or next to a
# word for a defect.
SECURITY_MESSAGE_RE = re.compile(
    r"CVE-\d|GHSA-|\bXSS\b|\bSQLi\b|\bSQL injection\b|vulnerab"
    r"|^security\b|^(?!(ci|docs|test|build|chore)\()\w+\([^)]*\bsecurity\b[^)]*\)"
    r"|\bsecurity (fix|issue|bug|hole|flaw)",
    re.IGNORECASE,
)

# Squashed branch merges carry other people's work under one author.
BRANCH_MERGE_RE = re.compile(r"^Merge (branch|remote-tracking branch|release|.+ into (develop|\d))\b")

# login -> author names or emails to accept for commits that GitHub links to
# no account. Commits it does link never need an entry here.
#
# An alias containing "@" is a commit email. Use one when the stored name is a
# bare first name that other authors share ("Dmitry" also commits from
# another address); a login with an email alias is not matched by name.
FOUNDER_ALIASES = {
    "jpobeda": ["jpobeda@users.noreply.github.com", "jpobeda"],
    "nerosketch": ["nerosketch@gmail.com", "nerosketch"],
    "zersh01": ["zersh@mail.ru", "zersh01"],
}


# second account (lowercase) -> the login this person is listed under.
SECOND_ACCOUNTS = {
    "seanmancini": "bmfmancini",
    "thomasvincent": "somethingwithproof",
}


def run(cmd: list[str]) -> str:
    # stderr is left alone so the job log shows why gh or git failed.
    return subprocess.run(cmd, stdout=subprocess.PIPE, text=True, check=True).stdout


def gh_api(path: str, paginate: bool = False) -> list | dict:
    cmd = ["gh", "api", path]
    if paginate:
        cmd.append("--paginate")
    return json.loads(run(cmd) or "[]")


def is_bot(login: str, avatar_url: str) -> bool:
    login_l = login.lower()
    if login_l in BOT_LOGINS or "weblate" in login_l:
        return True
    return any(marker in (avatar_url or "") for marker in BOT_AVATAR_MARKERS)


def load_contributors() -> dict:
    return json.loads(CONTRIBUTORSRC.read_text(encoding="utf-8"))


def fetch_current_contributors() -> list[dict]:
    return gh_api(f"repos/{REPO}/contributors", paginate=True)


def merge_new_contributors(config: dict) -> bool:
    existing_logins = {c["login"].lower() for c in config["contributors"]}
    changed = False
    for c in fetch_current_contributors():
        login = c.get("login", "")
        if not login or login.lower() in existing_logins or login.lower() in SECOND_ACCOUNTS:
            continue
        if is_bot(login, c.get("avatar_url", "")):
            continue
        config["contributors"].append(
            {
                "login": login,
                "name": login,
                "avatar_url": c.get("avatar_url", ""),
                "profile": f"https://github.com/{login}",
                "contributions": ["code"],
            }
        )
        existing_logins.add(login.lower())
        changed = True
    return changed


def git_commits() -> list[dict]:
    """Non-merge commits of the checked-out branch, newest first."""
    # NUL is the one character a commit name or message cannot contain.
    raw = run(
        ["git", "-c", "core.quotepath=off", "log", "--no-merges", "--name-only", "--date=format:%Y-%m"]
        + ["--pretty=format:%x00%H%x00%ad%x00%an%x00%ae%x00%s"]
    )
    fields = raw.split("\0")[1:]
    commits = []
    for sha, month, name, email, rest in zip(*[iter(fields)] * 5, strict=True):
        subject, *paths = rest.split("\n")
        if BRANCH_MERGE_RE.search(subject):
            continue
        commits.append(
            {
                "sha": sha,
                "month": month,
                "name": name.strip().lower(),
                "email": email.strip().lower(),
                "paths": {path.strip() for path in paths if path.strip()},
                "messages": [subject],
            }
        )
    return commits


def resolve_logins(commits: list[dict]) -> dict[str, str]:
    """Map each author email to the login GitHub credits it to.

    GitHub links commits to accounts by email, so one commit per email answers
    for all of them. Emails that no account claims are left out.
    """
    owner, name = REPO.split("/", 1)
    samples: dict[str, str] = {}
    for commit in commits:
        samples.setdefault(commit["email"], commit["sha"])

    logins: dict[str, str] = {}
    emails = list(samples)
    for start in range(0, len(emails), LOGIN_BATCH):
        batch = emails[start : start + LOGIN_BATCH]
        fields = "\n".join(
            f'c{i}: object(oid: "{samples[email]}") {{ ... on Commit {{ author {{ user {{ login }} }} }} }}'
            for i, email in enumerate(batch)
        )
        query = f'query {{ repository(owner: "{owner}", name: "{name}") {{\n{fields}\n}} }}'
        found = json.loads(run(["gh", "api", "graphql", "-f", f"query={query}"]))["data"]["repository"]
        for i, email in enumerate(batch):
            # A commit that exists only locally comes back as null.
            user = ((found[f"c{i}"] or {}).get("author") or {}).get("user")
            if user:
                logins[email] = user["login"]
    return logins


def load_author_activity() -> dict[str, dict[str, list[dict]]]:
    """Group commits by GitHub login, or by author name and email without one."""
    commits = git_commits()
    logins = resolve_logins(commits)
    authors: dict[str, dict[str, list[dict]]] = {"login": {}, "name": {}}
    for commit in commits:
        login = logins.get(commit["email"])
        if login:
            listed = SECOND_ACCOUNTS.get(login.lower(), login)
            authors["login"].setdefault(listed.lower(), []).append(commit)
            continue
        for key in {commit["name"], commit["email"]}:
            authors["name"].setdefault(key, []).append(commit)
    return authors


def badges_for(activity: dict) -> set[str]:
    badges: set[str] = set()
    for path in activity["paths"]:
        for pattern, badge in PATH_BADGES:
            if pattern.search(path):
                badges.add(badge)
    if any(SECURITY_MESSAGE_RE.search(m) for m in activity["messages"]):
        badges.add("security")
    if activity["paths"] or activity["messages"]:
        badges.add("code")
    return badges


def ordered_badges(current: list[str], badges: set[str]) -> list[str]:
    """Order badges by BADGE_ORDER, keeping curated types it does not list."""
    known = [b for b in BADGE_ORDER if b in badges]
    return known + [b for b in current if b in badges and b not in BADGE_ORDER]


def contributor_commits(contributor: dict, authors: dict[str, dict[str, list[dict]]]) -> list[dict]:
    login = contributor["login"].lower()
    aliases = [alias.lower() for alias in FOUNDER_ALIASES.get(contributor["login"], [])]
    names = [login, *aliases]
    if not any("@" in alias for alias in aliases):
        names.append(contributor.get("name", "").lower())

    commits = {commit["sha"]: commit for commit in authors["login"].get(login, [])}
    for name in names:
        commits.update((commit["sha"], commit) for commit in authors["name"].get(name, []))
    return list(commits.values())


def activity_score(commits: list[dict]) -> float:
    """Add up log2(1 + commits) over the months with commits.

    Every active month counts, and further commits in the same month count
    less and less, so splitting work into small commits gains little.
    """
    months = Counter(commit["month"] for commit in commits)
    return sum(math.log2(1 + count) for count in months.values())


def about_groups() -> list[set[str]]:
    """Names credited in about.php, one set per entry in ABOUT_GROUPS."""
    text = ABOUT.read_text(encoding="utf-8")
    groups = []
    for heading in ABOUT_GROUPS:
        block = re.search(rf"__\('{heading}'\).*?<ul[^>]*>(.*?)</ul>", text, re.DOTALL)
        # "Chris Bell (Windows) <i>(BSOD2600)</i>" credits Chris Bell.
        names = {name.strip() for name in re.findall(r"<li[^>]*>([^<(]+)", block[1])} if block else set()
        if not names:
            raise RuntimeError(f"about.php credits nobody under '{heading}'")
        groups.append(names)
    return groups


def order_contributors(config: dict, scores: dict[str, float]) -> bool:
    groups = about_groups()

    def rank(contributor: dict) -> tuple[int, float]:
        name = contributor.get("name", "")
        group = next((i for i, names in enumerate(groups) if name in names), len(groups))
        return group, -scores.get(contributor["login"], 0.0)

    # The sort is stable, so ties keep the order they had.
    before = list(config["contributors"])
    config["contributors"].sort(key=rank)
    return config["contributors"] != before


def refresh_path_badges(config: dict, evidence: dict | None = None, scores: dict | None = None) -> bool:
    authors = load_author_activity()
    changed = False
    for contributor in config["contributors"]:
        sources: dict[str, list[str]] = {}
        commits = contributor_commits(contributor, authors)
        if scores is not None:
            scores[contributor["login"]] = activity_score(commits)
        for commit in commits:
            for badge in badges_for(commit):
                sources.setdefault(badge, []).append(commit["sha"][:10])
        if evidence is not None:
            evidence.setdefault(contributor["login"], {}).update(sources)
        before = set(contributor["contributions"])
        after = before | set(sources)
        if after != before:
            contributor["contributions"] = ordered_badges(contributor["contributions"], after)
            changed = True
    return changed


def reviewed_prs(prs: dict) -> dict[str, list[int]]:
    reviewers: dict[str, list[int]] = {}
    for pr in prs["nodes"]:
        authors = {(review.get("author") or {}).get("login") for review in pr["reviews"]["nodes"]}
        for login in authors - {None, ""}:
            reviewers.setdefault(login.lower(), []).append(pr.get("number"))
    return reviewers


def fetch_reviewers() -> dict[str, list[int]]:
    """Map each recent reviewer to the pull requests they reviewed."""
    query = (
        """
    query($cursor: String) {
      repository(owner: "Cacti", name: "cacti") {
        pullRequests(states: MERGED, first: %d, after: $cursor, orderBy: {field: UPDATED_AT, direction: DESC}) {
          pageInfo { hasNextPage endCursor }
          nodes { number reviews(first: 20) { nodes { author { login } } } }
        }
      }
    }
    """
        % REVIEW_PR_PAGE_SIZE
    )

    reviewers: dict[str, list[int]] = {}
    cursor = None
    for _ in range(REVIEW_PR_PAGES):
        args = ["gh", "api", "graphql", "-f", f"query={query}"]
        if cursor:
            args += ["-f", f"cursor={cursor}"]
        data = json.loads(run(args))
        prs = data["data"]["repository"]["pullRequests"]
        for login, numbers in reviewed_prs(prs).items():
            reviewers.setdefault(login, []).extend(numbers)
        if not prs["pageInfo"]["hasNextPage"]:
            break
        cursor = prs["pageInfo"]["endCursor"]

    return reviewers


def refresh_review_badges(config: dict, evidence: dict | None = None) -> bool:
    reviewers = fetch_reviewers()

    changed = False
    by_login = {c["login"].lower(): c for c in config["contributors"]}
    for login, numbers in reviewers.items():
        if is_bot(login, ""):
            continue
        contributor = by_login.get(SECOND_ACCOUNTS.get(login, login).lower())
        if contributor is None:
            continue
        if evidence is not None:
            # Code spans keep GitHub from adding a reference to each PR's timeline.
            evidence.setdefault(contributor["login"], {})["review"] = [f"`#{number}`" for number in numbers]
        if "review" not in contributor["contributions"]:
            contributor["contributions"] = ordered_badges(
                contributor["contributions"], set(contributor["contributions"]) | {"review"}
            )
            changed = True
    return changed


def cell_html(contributor: dict, width_pct: str) -> str:
    links = "".join(
        f'<span title="{EMOJI[badge][1]}">{EMOJI[badge][0]}</span>'
        for badge in BADGE_ORDER
        if badge in contributor["contributions"]
    )
    return (
        f'        <td align="center" valign="top" width="{width_pct}">'
        f'<a href="{contributor["profile"]}">'
        f'<img src="{contributor["avatar_url"]}" width="100px;" alt="{contributor["name"]}"/>'
        f'<br /><sub><b>{contributor["name"]}</b></sub></a>'
        f'<br />{links}</td>'
    )


def render_table(config: dict) -> str:
    per_line = config["contributorsPerLine"]
    width_pct = f"{math.floor((100 / per_line) * 100) / 100:.2f}%"
    contributors = config["contributors"]

    rows = []
    for i in range(0, len(contributors), per_line):
        chunk = contributors[i : i + per_line]
        cells = "\n".join(cell_html(c, width_pct) for c in chunk)
        rows.append(f"      <tr>\n{cells}\n      </tr>")

    return (
        "<!-- markdownlint-disable -->\n"
        "<table>\n"
        "  <tbody>\n" + "\n".join(rows) + "\n  </tbody>\n"
        "</table>\n"
        "<!-- markdownlint-restore -->"
    )


def update_readme(config: dict) -> bool:
    text = README.read_text(encoding="utf-8")
    start_marker = "<!-- ALL-CONTRIBUTORS-LIST:START - Do not remove or modify this section -->"
    end_marker = "<!-- ALL-CONTRIBUTORS-LIST:END -->"
    start = text.index(start_marker) + len(start_marker)
    end = text.index(end_marker)
    new_text = text[:start] + "\n" + render_table(config) + "\n\n" + text[end:]
    if new_text == text:
        return False
    README.write_text(new_text, encoding="utf-8")
    return True


def history_length(today: date) -> str:
    months = (today.year - FIRST_COMMIT.year) * 12 + today.month - FIRST_COMMIT.month
    if today.day < FIRST_COMMIT.day:
        months -= 1
    # Every month has an 18th, so the last monthly anniversary is a real date.
    years, month = divmod(FIRST_COMMIT.month - 1 + months, 12)
    days = (today - FIRST_COMMIT.replace(year=FIRST_COMMIT.year + years, month=month + 1)).days
    units = [(months // 12, "year"), (months % 12, "month"), (days, "day")]
    parts = [f"{count} {unit}{'' if count == 1 else 's'}" for count, unit in units if count]
    if len(parts) > 2:
        return f"{', '.join(parts[:-1])}, and {parts[-1]}"
    return " and ".join(parts)


def pending_readme() -> str:
    """README of the update branch, or nothing when there is no such branch."""
    branch = os.environ.get("UPDATE_BRANCH", "")
    result = subprocess.run(["git", "show", f"origin/{branch}:README.md"], capture_output=True, encoding="utf-8")
    return result.stdout if result.returncode == 0 else ""


def history_sentence(today: date, commits: int) -> str:
    return (
        f"As of {today:%B} {today.day}, {today.year}, this repository holds {history_length(today)} of history"
        f" and {commits:,} commits."
    )


def pending_figures(text: str, today: date, commits: int) -> tuple[date, int] | None:
    """Date and commit count in text, if this script wrote exactly that text earlier."""
    match = re.match(r"\nAs of (\w+ \d+, \d+), .* and ([\d,]+) commits\.", text)
    if not match:
        return None
    try:
        figures = datetime.strptime(match[1], "%B %d, %Y").date(), int(match[2].replace(",", ""))
    except ValueError:
        return None
    if figures[0] > today or figures[1] > commits or text != f"\n{history_sentence(*figures)}\n":
        return None
    return figures


def update_history(today: date, commits: int, pending: str) -> None:
    """Write the age and size of the repository into the README.

    Both change every day. When the open pull request differs in nothing else,
    its figures are kept, because a new push would dismiss its approvals.
    """
    text = README.read_text(encoding="utf-8")
    head, rest = text.split(HISTORY_START)
    tail = rest.split(HISTORY_END)[1]
    before, after = head + HISTORY_START, HISTORY_END + tail
    if pending.startswith(before) and pending.endswith(after):
        # The branch can hold anything, so only figures are taken from it.
        kept = pending_figures(pending[len(before) : -len(after)], today, commits)
        today, commits = kept or (today, commits)
    README.write_text(f"{before}\n{history_sentence(today, commits)}\n{after}", encoding="utf-8")


def merged_pull_requests(first: date, last: date, author: str = "") -> int:
    # Public only, so a run with a maintainer's token counts the same as the workflow's.
    # An incomplete search returns a low count. Text here makes int() raise, which keeps the old table.
    jq = 'if .incomplete_results then "incomplete" else .total_count end'
    query = f"org:{REPO.split('/')[0]} is:pr is:merged is:public merged:{first}..{last}{author}"
    return int(run(["gh", "api", "-X", "GET", "search/issues", "-f", f"q={query}", "--jq", jq]))


def growth_text(through: date, counts: list[list[int]], bots: int) -> str:
    years = range(through.year - GROWTH_YEARS + 1, through.year + 1)
    names = ["Commits to `develop`", "Pull requests merged in public Cacti repositories", "Official plugins"]
    return "\n".join(
        [
            f"| Activity | {' | '.join(map(str, years))} |",
            "|---" + "|---:" * GROWTH_YEARS + "|",
            *(f"| {name} | {' | '.join(f'{count:,}' for count in row)} |" for name, row in zip(names, counts)),
            "",
            f"<sub>Counted through {through:%B} {through.day}, {through.year}. The {through.year} pull requests include"
            f" {bots:,} opened by bots. Plugins are counted from the date their repository was created.</sub>",
        ]
    )


def growth_table(through: date) -> str:
    """Activity per year, up to and including the day in through."""
    years = range(through.year - GROWTH_YEARS + 1, through.year + 1)
    spans = [(date(year, 1, 1), min(date(year, 12, 31), through)) for year in years]
    commits = [
        # --since would stop at the first older commit, and dates are not in order.
        int(run(["git", "rev-list", "--count", f"--since-as-filter={a}T00:00:00Z", f"--until={b}T23:59:59Z", "HEAD"]))
        for a, b in spans
    ]
    merged = [merged_pull_requests(a, b) for a, b in spans]
    bots = sum(merged_pull_requests(*spans[-1], f" author:app/{app}") for app in ("dependabot", "github-actions"))

    endpoint = f"orgs/{REPO.split('/')[0]}/repos?type=public&per_page=100"
    lines = run(["gh", "api", "--paginate", endpoint, "--jq", ".[] | @json"]).splitlines()
    repos = [json.loads(line) for line in lines]
    created = [repo["created_at"][:10] for repo in repos if repo["name"].startswith("plugin_") and repo["size"]]
    plugins = [sum(day <= last.isoformat() for day in created) for _, last in spans]

    return growth_text(through, [commits, merged, plugins], bots)


def growth_block(text: str) -> tuple[str, date | None]:
    """Text between the activity markers, and the last day it counts."""
    match = re.search(re.escape(GROWTH_START) + "(.*?)" + re.escape(GROWTH_END), text, re.DOTALL)
    if not match:
        return "", None
    counted = re.search(r"Counted through (\w+ \d+, \d+)\.", match[1])
    return match[1], datetime.strptime(counted[1], "%B %d, %Y").date() if counted else None


def update_growth(today: date, pending: str = "") -> None:
    """Refresh the activity table once a month.

    Counts stop at the end of the last whole month. A table already in the open
    pull request is kept, so a rerun does not change it and dismiss approvals.
    """
    text = README.read_text(encoding="utf-8")
    old, counted = growth_block(text)
    through = today.replace(day=1) - timedelta(days=1)
    if not old or (counted and counted >= through):
        return
    try:
        table, _ = growth_block(pending)
        # The branch of the open pull request can hold anything, so only this script's own text is kept.
        written = re.escape(growth_text(through, [[0] * GROWTH_YEARS] * 3, 0)).replace(r"\ 0\ ", r"\ [\d,]+\ ")
        if not re.fullmatch(f"\n{written}\n", table):
            table = f"\n{growth_table(through)}\n"
    except (subprocess.CalledProcessError, ValueError) as error:
        # The contributor list does not depend on these counts.
        print(f"activity table not refreshed: {error}")
        return
    README.write_text(text.replace(GROWTH_START + old, GROWTH_START + table), encoding="utf-8")


def badge_evidence(badge: str, sources: list[str]) -> str:
    if not sources:
        return badge
    shown = ", ".join(sources[:EVIDENCE_LIMIT])
    if len(sources) > EVIDENCE_LIMIT:
        shown += f" and {len(sources) - EVIDENCE_LIMIT} more"
    return f"{badge} ({shown})"


def describe_changes(before: dict[str, set[str]], config: dict, evidence: dict, notes: list[str]) -> str:
    """Pull request body: who is new, which badges are new, and why.

    Commit subjects and author names stay out of it. They are arbitrary text,
    and could close issues or notify people from the body.
    """
    added, updated = [], []
    for contributor in config["contributors"]:
        login = contributor["login"]
        new = [b for b in contributor["contributions"] if b not in before.get(login, set())]
        if not new:
            continue
        sources = evidence.get(login, {})
        badges = ", ".join(badge_evidence(badge, sources.get(badge, [])) for badge in new)
        line = f"- [{login}](https://github.com/{login}): {badges}"
        (updated if login in before else added).append(line)

    if not added and not updated and not notes:
        return "No contributor changes.\n"

    sections = ["Automated contributor metadata refresh."]
    if added or updated:
        sections[0] += (
            " Badges come from file paths, commit subjects and recent reviews,"
            " so check the linked commits before approving."
        )
    sections += notes
    if added:
        sections.append("### New contributors\n\n" + "\n".join(added))
    if updated:
        sections.append("### New badges\n\n" + "\n".join(updated))
    return "\n\n".join(sections) + "\n"


def main() -> None:
    config = load_contributors()
    before = {c["login"]: set(c["contributions"]) for c in config["contributors"]}
    evidence: dict[str, dict[str, list[str]]] = {}
    scores: dict[str, float] = {}

    changed = False
    changed |= merge_new_contributors(config)
    changed |= refresh_path_badges(config, evidence, scores)
    changed |= refresh_review_badges(config, evidence)

    notes = []
    if order_contributors(config, scores):
        changed = True
        notes.append("The order follows the latest activity.")
    if changed:
        CONTRIBUTORSRC.write_text(json.dumps(config, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
    # Runs every time, so a table edited by hand goes back to matching the list.
    if update_readme(config) and not changed:
        changed = True
        notes.append("The README table did not match `.all-contributorsrc` and was generated again.")

    # Not a reason to open a pull request, so only refreshed along with one.
    if changed:
        commits = int(run(["git", "rev-list", "--count", "HEAD"]))
        today = datetime.now(timezone.utc).date()
        # First, because update_history() compares the rest of the README with the open pull request.
        pending = pending_readme()
        update_growth(today, pending)
        update_history(today, commits, pending)

    summary = os.environ.get("CONTRIBUTOR_SUMMARY")
    if summary:
        Path(summary).write_text(describe_changes(before, config, evidence, notes), encoding="utf-8")

    print("contributors updated" if changed else "no contributor changes detected")


if __name__ == "__main__":
    main()
