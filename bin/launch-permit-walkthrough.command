#!/bin/zsh -l
set -eu

cd "${0:A:h}/.."
zmodload zsh/system
lock="$PWD/storage/app/walkthrough-companion.lock"
touch "$lock"
if ! zsystem flock -t 0 -f walkthrough_lock "$lock"; then
    print 'The Walkthrough Companion is already launching or running. Switch to its Chromium window.'
    exit 0
fi

# Terminal runs the same local launcher used by the manual and Chromium rehearsals.
bin/lgu-permit-walkthrough manual
