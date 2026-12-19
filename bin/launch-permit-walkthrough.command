#!/bin/zsh -l
set -eu

cd "${0:A:h}/.."
zmodload zsh/system
lock="$PWD/storage/app/walkthrough-companion.lock"
touch "$lock"
if ! zsystem flock -t 0 -f walkthrough_lock "$lock"; then
    print 'The Walkthrough Companion is already launching or running. Use the Guided Commissioning button to reopen its browser tab.'
    exit 0
fi

# Publish the private loopback URL for the authorized Guided Commissioning request.
umask 077
mkdir -p "$PWD/storage/app/private"
export PERMIT_COMPANION_DISCOVERY_FILE="$PWD/storage/app/private/walkthrough-viewer-url"
bin/lgu-permit-walkthrough browser
