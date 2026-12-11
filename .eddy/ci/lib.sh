# shellcheck shell=bash
##
# Functions that 2 or more scripts in this directory use.
#
# Source it from a script with:
#   . "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

# Print an error annotation and exit with 1.
fail() {
  echo "::error::$*"
  exit 1
}

# Print the image reference that the template's dev container names, such as
# 'eddy-devcontainer-php8.3:5.4.0@sha256:...'.
template_image() {
  grep -oE 'eddy-devcontainer-php[0-9.]+:[^"]+' .devcontainer/devcontainer.json
}

# Print the manifest digest of an image, such as 'sha256:...'.
image_digest() {
  docker buildx imagetools inspect "${1}" --format '{{json .Manifest.Digest}}' | jq -r .
}

# Download a URL into the current directory. GitHub's release downloads fail
# now and then with a non-standard status, such as 618, which curl doesn't
# retry by default.
download() {
  curl -fsSLO --retry 5 --retry-all-errors --retry-delay 5 "${1}"
}

# Print the highest 'X.Y.Z' version among the lines on standard input, or
# nothing when no line is one.
highest_version() {
  { grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' || true; } | sort -V | tail -n 1
}

# Print the tags of the published releases of a repository, pre-releases
# included.
published_releases() {
  gh release list --repo "${1}" --exclude-drafts --limit 1000 --json tagName --jq '.[].tagName'
}

# Print 'draft', 'published' or 'none' for the release of a tag in the
# repository that GH_REPO names.
release_state() {
  local tag="${1}"
  local state

  if ! state="$(gh release view "${tag}" --json isDraft --jq 'if .isDraft then "draft" else "published" end' 2>"${RUNNER_TEMP}/release-view.log")"; then
    if ! grep -q 'release not found' "${RUNNER_TEMP}/release-view.log"; then
      cat "${RUNNER_TEMP}/release-view.log" >&2
      echo "::error::Could not read release '${tag}'." >&2
      return 1
    fi
    state='none'
  fi

  echo "${state}"
}

# Exit with 0 when the published release of a tag in GH_REPO holds the same
# copy of a local asset, with 1 when it holds another copy or none, and with 2
# when the asset can't be downloaded.
release_published_with() {
  local tag="${1}"
  local asset="${2}"
  local name
  local published_dir="${RUNNER_TEMP}/published"

  name="$(basename "${asset}")"
  mkdir -p "${published_dir}"

  if ! gh release download "${tag}" --dir "${published_dir}" --pattern "${name}" 2>"${RUNNER_TEMP}/release-download.log"; then
    # A release without the asset, or without any asset, fails the download
    # with 1 of these messages.
    grep -qE 'no assets (match|to download)' "${RUNNER_TEMP}/release-download.log" && return 1
    cat "${RUNNER_TEMP}/release-download.log" >&2
    return 2
  fi

  cmp -s "${published_dir}/${name}" "${asset}"
}
