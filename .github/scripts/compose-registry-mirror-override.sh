#!/usr/bin/env bash
#
# Turn a resolved compose config into an override that pulls every Docker
# Hub image through a pull-through mirror instead.
#
# Used by compose_pull in ci/ciLibrary.source only after pulls from Docker
# Hub have failed every retry, e.g. when Docker Hub locks out the runner's
# IP ("too many failed login attempts for username or IP address"). Fork
# PRs get no Docker Hub credentials and pull anonymously, so they hit that
# lockout first. Docker Hub stays the default.
#
# dockerd's own registry-mirrors setting does not help here: on GitHub's
# runners it fails mirror.gcr.io with "unauthorized: authentication failed"
# and falls back to Docker Hub. Pulling mirror.gcr.io/<repo> by name works,
# and a retagged copy does not satisfy a digest-pinned image reference, so
# the override names the mirror directly. Digests are kept, so the mirror
# cannot substitute different content.
#
# Input (stdin)
#   `docker compose config --format json`
#
# Output (stdout)
#   A compose override, as JSON, setting `image` for each service whose
#   image comes from Docker Hub. Services that build locally or pull from
#   another registry are left out.
#
# Inputs (env)
#   MIRROR_HOST   optional, default "mirror.gcr.io".
#
# Exit codes
#   0   override written
#   1   stdin is not a compose config

set -euo pipefail

main() {
    local mirror_host="${MIRROR_HOST:-mirror.gcr.io}"

    # A reference names another registry when its first path component
    # looks like a host: it has a dot or a port, or is "localhost". Docker
    # Hub references are rewritten with their implicit "library/" made
    # explicit, since the mirror needs the full repository path.
    if ! jq --arg mirror "${mirror_host}" '
        def from_docker_hub:
            (split("/") | .[0]) as $first
            | (split("/") | length) == 1
              or $first == "docker.io"
              or ($first | test("[.:]") or . == "localhost" | not);
        def repository_path:
            sub("^docker\\.io/"; "")
            | if contains("/") then . else "library/" + . end;
        if (.services | type) != "object" then
            error("not a compose config")
        else
            {
                services: (
                    .services
                    | with_entries(
                        select((.value.image | type) == "string"
                            and .value.build == null
                            and (.value.image | from_docker_hub))
                        | .value = {image: ($mirror + "/" + (.value.image | repository_path))}
                    )
                )
            }
        end
    '; then
        echo '::error::Could not build a registry mirror override from the compose config.' >&2
        return 1
    fi
}

main "$@"
