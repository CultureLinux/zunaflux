#!/usr/bin/env sh

set -eu

workflow=.github/workflows/ci.yml

grep -Eq 'uses: actions/checkout@[0-9a-f]{40} # v7' "$workflow"
grep -Eq 'uses: actions/setup-node@[0-9a-f]{40} # v7' "$workflow"
grep -Fq 'node-version: 24' "$workflow"
grep -Fq 'name: Prepare Symfony test environment' "$workflow"
grep -Fq 'touch .env' "$workflow"
grep -Fq 'APP_ENV: test' "$workflow"
grep -Fq 'php85 vendor/bin/phpunit' "$workflow"
