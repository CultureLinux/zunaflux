#!/usr/bin/env sh

set -eu

workflow='.github/workflows/ci.yml'

test -f "$workflow"
grep -Fq 'pull_request:' "$workflow"
grep -Fq 'workflow_call:' "$workflow"
grep -Fq 'main' "$workflow"
if grep -Eq '^[[:space:]]*tags:' "$workflow"; then
    printf '%s\n' 'Tag validation must only run through publication.' >&2
    exit 1
fi
grep -Fq 'mariadb:10.11' "$workflow"
grep -Fq 'php85 vendor/bin/phpunit' "$workflow"
grep -Fq 'tests/JavaScript' "$workflow"

if grep -Eq 'docker/(login|build-push)-action|docker login|docker push' "$workflow"; then
    printf '%s\n' 'CI must not authenticate or push an image.' >&2
    exit 1
fi

# Every external action is pinned by commit SHA (the version stays in a trailing comment for Dependabot).
# Local reusable workflows (./...) are exempt.
for file in .github/workflows/*.yml; do
    if grep -E '^[[:space:]-]*uses:[[:space:]]' "$file" | grep -Ev 'uses:[[:space:]]+\./' | grep -Evq '@[0-9a-f]{40}[[:space:]]+#'; then
        printf '%s\n' "An action in $file is not pinned by commit SHA." >&2
        exit 1
    fi
done
