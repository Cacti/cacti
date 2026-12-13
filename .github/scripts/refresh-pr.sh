#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Proposes regenerated files through a dedicated pull request.
#
# Usage: refresh-pr.sh --branch NAME --message MSG --title TITLE
#                      --body-file FILE [--base BRANCH] -- FILE...
#
# Run it from a checkout of the base branch whose working tree holds the
# regenerated FILEs. The token comes from GH_TOKEN, and is used for git and gh
# only while this script runs.
#
# - When the FILEs match the base branch, there is nothing to propose.
# - When they match the open refresh branch, the branch is left alone: a
#   push would only dismiss approvals and restart CI for the same content.
# - Otherwise the FILEs are committed with a sign-off on top of the base and
#   force-pushed to the refresh branch, which is rebuilt on every refresh.
#
# The pull request is then opened, or its title and body updated. Any git or
# API failure exits non-zero.
set -euo pipefail

usage() {
	sed -n 6,7p "$0" | sed 's/^# \{0,1\}//' >&2
	exit 2
}

branch=''
base='develop'
message=''
title=''
body_file=''
while [[ $# -gt 0 ]]; do
	case $1 in
		--branch) branch=${2-}; shift 2 ;;
		--base) base=${2-}; shift 2 ;;
		--message) message=${2-}; shift 2 ;;
		--title) title=${2-}; shift 2 ;;
		--body-file) body_file=${2-}; shift 2 ;;
		--) shift; break ;;
		*) usage ;;
	esac
done
files=("$@")

if [[ -z $branch || -z $message || -z $title || -z $body_file || ${#files[@]} -eq 0 ]]; then
	usage
fi
if [[ -z ${GH_TOKEN:-} ]]; then
	echo 'refresh-pr: GH_TOKEN is not set' >&2
	exit 2
fi
if [[ ! -f $body_file ]]; then
	echo "refresh-pr: body file $body_file does not exist" >&2
	exit 2
fi

if git diff --quiet HEAD -- "${files[@]}"; then
	echo "refresh-pr: no changes against $base"
	exit 0
fi

repo=${GITHUB_REPOSITORY:-}
repo_args=()
if [[ -n $repo ]]; then
	repo_args=(--repo "$repo")
fi

# The credential helper exists only while this script runs.
trap 'git config --global --unset-all credential.https://github.com.helper >/dev/null 2>&1 || true' EXIT
gh auth setup-git

push=true
# ls-remote exits 2 when the branch does not exist; anything else is an error.
remote_rc=0
git ls-remote --exit-code --heads origin "$branch" >/dev/null || remote_rc=$?
if [[ $remote_rc -ne 0 && $remote_rc -ne 2 ]]; then
	echo "refresh-pr: could not query origin for $branch" >&2
	exit 1
fi
if [[ $remote_rc -eq 0 ]]; then
	git fetch --no-tags --quiet origin "+refs/heads/$branch:refs/remotes/origin/$branch"
	if git diff --quiet "origin/$branch" -- "${files[@]}"; then
		echo "refresh-pr: $branch already holds these changes; not pushing"
		push=false
	fi
fi

if [[ $push == true ]]; then
	git config user.name 'github-actions[bot]'
	git config user.email '41898282+github-actions[bot]@users.noreply.github.com'
	git checkout --quiet -B "$branch"
	git add -- "${files[@]}"
	git commit --quiet -s -m "$message"
	git push --force origin "HEAD:refs/heads/$branch"
fi

existing=$(gh pr list ${repo_args[@]+"${repo_args[@]}"} --head "$branch" --base "$base" --state open --json number --jq '.[0].number // empty')
if [[ -n $existing ]]; then
	gh pr edit "$existing" ${repo_args[@]+"${repo_args[@]}"} --title "$title" --body-file "$body_file"
	echo "refresh-pr: updated #$existing"
else
	gh pr create ${repo_args[@]+"${repo_args[@]}"} --base "$base" --head "$branch" --title "$title" --body-file "$body_file"
fi
