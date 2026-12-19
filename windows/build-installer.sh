#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
# SPDX-License-Identifier: GPL-3.0-or-later

# Builds the Windows server installer, dist/field-day-commander-server-setup-<version>.exe,
# from the committed code at HEAD. Runs on Linux with Docker; nothing needs
# Windows. Uncommitted changes are left out, so commit first.
#
#   windows/build-installer.sh
#
# Composer and Node run in containers pinned to the same images as the
# Dockerfile. NSIS and cabextract run from the host if they're installed, or
# a container.
# WinSW and the Microsoft Visual C++ runtime are downloaded and checked against
# the SHA-256 sums below, and FrankenPHP against the digest GitHub reports for
# it, which needs jq.
#
# With SIGNING_TOKEN set, as in the Windows installer workflow, it signs every
# bundled program and DLL that isn't signed yet, then the uninstaller and the
# installer, through windows/sign-windows.sh. Signing needs makensis installed.
set -euo pipefail

# Same FrankenPHP as deploy.sh and the Dockerfile. Its Windows build bundles
# the official PHP for Windows (8.6) with the extension DLLs. FrankenPHP
# rebuilds the latest release's assets every night, so a pinned SHA-256 goes
# stale within a day. As in deploy.sh, the zip is checked against the digest
# GitHub reports for the asset at build time instead.
FRANKENPHP_VERSION="1.14.2"
# Runs PHP and FrankenPHP as Windows services. The .NET Framework build uses
# the runtime built into Windows 10 and 11.
WINSW_VERSION="2.12.0"
WINSW_SHA256="b5066b7bbdfba1293e5d15cda3caaea88fbeab35bd5b38c41c913d492aadfc4f"
# PHP for Windows needs the Microsoft Visual C++ runtime (vcruntime140.dll,
# vcruntime140_1.dll, msvcp140.dll), which a fresh Windows doesn't have. The
# three DLLs are taken out of Microsoft's installer for it and put next to
# php.exe, which Microsoft allows. The installer itself isn't shipped:
# Microsoft Defender deleted a setup program that carried it and ran it
# quietly. The URL is the one https://aka.ms/vs/18/release/vc_redist.x64.exe
# redirects to; take a newer one from there, with the file's version.
VC_REDIST_VERSION="14.52.37025"
VC_REDIST_URL="https://download.visualstudio.microsoft.com/download/pr/c5d455ba-0384-409f-a5c4-c8faba4b0205/7ACA0477C32519E54D888102ECF02495C8C05F83D61858A73BF75958DDC29835/VC_redist.x64.exe"
VC_REDIST_SHA256="7aca0477c32519e54d888102ecf02495c8c05f83d61858a73bf75958ddc29835"

COMPOSER_IMAGE="composer:2.10.3"
NODE_IMAGE="node:22.23.3-alpine"
NSIS_IMAGE="ubuntu:24.04"

repo=$(cd -- "$(dirname -- "$0")/.." && pwd)
cd "$repo"

version=$(tr -d '[:space:]' < VERSION)
# Windows wants four numbers: 26.11.1 becomes 26.11.1.0, and so does
# 26.11.1-dev.
case ${version%%-*} in
    [0-9]*.[0-9]*.[0-9]*) numeric="${version%%-*}.0" ;;
    *) numeric="0.0.0.0" ;;
esac

stage="$repo/build/windows-installer"
downloads="$repo/build/windows-downloads"
out="$repo/dist/field-day-commander-server-setup-$version.exe"
owner="$(id -u):$(id -g)"

log() { printf '==> %s\n' "$*"; }

# download URL FILE SHA256: fetch once, then always check the sum.
download() {
    local url=$1 file=$2 sum=$3
    # A cached copy that no longer matches, such as a FrankenPHP asset rebuilt
    # since, is downloaded again once.
    if [[ -f $file ]] && ! echo "$sum  $file" | sha256sum -c --quiet --status -; then
        rm -f "$file"
    fi
    if [[ ! -f $file ]]; then
        log "Downloading $(basename "$file")"
        curl -fsSL --proto '=https' --tlsv1.2 -o "$file.part" "$url"
        mv "$file.part" "$file"
    fi
    if ! echo "$sum  $file" | sha256sum -c --quiet -; then
        echo "Checksum mismatch for $file. Check the pinned sum." >&2
        exit 1
    fi
}

# github_asset_sha256 VERSION ASSET: the SHA-256 GitHub reports for a FrankenPHP
# release asset. FrankenPHP publishes no checksum file.
github_asset_sha256() {
    local version=$1 asset=$2 digest
    digest=$(curl -fsSL --proto '=https' --tlsv1.2 \
        "https://api.github.com/repos/php/frankenphp/releases/tags/v$version" \
        | jq -r --arg name "$asset" '.assets[] | select(.name == $name) | .digest // empty')
    if [[ ! $digest =~ ^sha256:[0-9a-f]{64}$ ]]; then
        echo "Could not read the SHA-256 of $asset $version from GitHub." >&2
        exit 1
    fi
    echo "${digest#sha256:}"
}

signing=
if [[ -n ${SIGNING_TOKEN:-} ]]; then
    if ! command -v makensis >/dev/null 2>&1; then
        echo "Signing needs makensis installed, not the container." >&2
        exit 1
    fi
    signing=1
fi

rm -rf "$stage"
mkdir -p "$stage" "$downloads" "$repo/dist"

log "Copying the code at $(git rev-parse --short HEAD)"
mkdir -p "$stage/app"
git archive HEAD | tar -x -C "$stage/app"
# Development, other deploy paths and this installer's own sources.
rm -rf "$stage/app"/{tests,docs,charts,docker,windows,.github,.claude} \
    "$stage/app"/{Dockerfile,docker-compose.yml,docker-compose.sail.yml,deploy.sh,update.sh,backup.sh,restore.sh,sonar-project.properties,phpunit.xml,CLAUDE.md}
rm -f "$stage/app"/bootstrap/cache/*.php

log "Installing PHP packages"
docker run --rm -v "$stage/app":/app -w /app --user "$owner" -e COMPOSER_HOME=/tmp/composer "$COMPOSER_IMAGE" \
    composer install --no-dev --optimize-autoloader --no-scripts --no-interaction --prefer-dist --quiet

log "Building the browser assets"
docker run --rm -v "$stage/app":/app -w /app --user "$owner" -e npm_config_cache=/tmp/npm "$NODE_IMAGE" \
    sh -c 'npm ci --ignore-scripts --no-audit --no-fund --loglevel=error && npm run build >/dev/null && rm -rf node_modules'

log "Adding FrankenPHP $FRANKENPHP_VERSION"
frankenphp_sha256=$(github_asset_sha256 "$FRANKENPHP_VERSION" frankenphp-windows-x86_64.zip)
download "https://github.com/php/frankenphp/releases/download/v$FRANKENPHP_VERSION/frankenphp-windows-x86_64.zip" \
    "$downloads/frankenphp-$FRANKENPHP_VERSION-windows-x86_64.zip" "$frankenphp_sha256"
mkdir -p "$stage/frankenphp"
unzip -q "$downloads/frankenphp-$FRANKENPHP_VERSION-windows-x86_64.zip" -d "$stage/frankenphp"
# Headers and libraries for building extensions aren't needed to run it.
rm -rf "$stage/frankenphp"/{dev,lib}

log "Adding WinSW $WINSW_VERSION"
download "https://github.com/winsw/winsw/releases/download/v$WINSW_VERSION/WinSW.NET461.exe" \
    "$downloads/WinSW-$WINSW_VERSION.NET461.exe" "$WINSW_SHA256"
mkdir -p "$stage/services"
cp "$downloads/WinSW-$WINSW_VERSION.NET461.exe" "$stage/services/WinSW.exe"

cp -r windows/server "$stage/server"

log "Adding the Microsoft Visual C++ runtime $VC_REDIST_VERSION"
download "$VC_REDIST_URL" "$downloads/vc_redist-$VC_REDIST_VERSION.x64.exe" "$VC_REDIST_SHA256"
# The installer holds cabinets, and one of those holds the DLLs with
# _amd64 on the end of their names.
vc_runtime="$repo/build/windows-vc-runtime"
rm -rf "$vc_runtime"
mkdir -p "$vc_runtime"
cp "$downloads/vc_redist-$VC_REDIST_VERSION.x64.exe" "$vc_runtime/vc_redist.exe"
unpack_vc_runtime='
    cd "$1"
    cabextract -q -d outer vc_redist.exe >/dev/null 2>&1 || true
    for cab in outer/*; do
        cabextract -q -d dlls -F "*140*.dll_amd64" "$cab" >/dev/null 2>&1 || true
    done
'
if command -v cabextract >/dev/null 2>&1; then
    sh -c "$unpack_vc_runtime" sh "$vc_runtime"
else
    docker run --rm -v "$repo":/src "$NSIS_IMAGE" sh -c '
        set -e
        apt-get update -qq >/dev/null
        apt-get install -y -qq --no-install-recommends cabextract >/dev/null
        sh -c "$1" sh /src/build/windows-vc-runtime
        chown -R "$2" /src/build/windows-vc-runtime
    ' sh "$unpack_vc_runtime" "$owner"
fi
for dll in vcruntime140.dll vcruntime140_1.dll msvcp140.dll; do
    if [[ ! -s "$vc_runtime/dlls/${dll}_amd64" ]]; then
        echo "$dll was not found in the Microsoft Visual C++ runtime installer." >&2
        exit 1
    fi
    cp "$vc_runtime/dlls/${dll}_amd64" "$stage/frankenphp/$dll"
done
cp -r windows/tools "$stage/tools"
cp -r LICENSES "$stage/LICENSES"

# has_signature FILE: true if the Windows program or DLL carries a signature,
# meaning its PE certificate table isn't empty.
has_signature() {
    local file=$1 pe magic table
    pe=$(od -An -tu4 -j60 -N4 "$file" | tr -d ' ')
    magic=$(od -An -tu2 -j$((pe + 24)) -N2 "$file" | tr -d ' ')
    # The certificate table is the fifth data directory, after the optional
    # header's fixed part: 96 bytes for 32-bit (PE32), 112 for 64-bit (PE32+).
    if [[ $magic == 523 ]]; then table=$((pe + 24 + 112 + 32)); else table=$((pe + 24 + 96 + 32)); fi
    [[ $(od -An -tu4 -j$((table + 4)) -N4 "$file" | tr -d ' ') != 0 ]]
}

if [[ -n $signing ]]; then
    # FrankenPHP, PHP, WinSW and Symfony's hiddeninput.exe come unsigned.
    # Files that are already signed, like Microsoft's runtime DLLs, keep their
    # own signature.
    unsigned=()
    while IFS= read -r -d '' file; do
        has_signature "$file" || unsigned+=("$file")
    done < <(find "$stage" -type f \( -iname '*.exe' -o -iname '*.dll' \) -print0)
    log "Signing ${#unsigned[@]} bundled programs and DLLs"
    windows/sign-windows.sh "${unsigned[@]}"
fi

log "Building the installer"
nsis_args=(-V2 -NOCD "-DVERSION=$version" "-DNUMERIC_VERSION=$numeric"
    "-DSTAGE=build/windows-installer" "-DOUT_FILE=dist/$(basename "$out")" windows/installer/server.nsi)
if [[ -n $signing ]]; then
    nsis_args=(-DSIGN=windows/sign-windows.sh "${nsis_args[@]}")
fi
if command -v makensis >/dev/null 2>&1; then
    makensis "${nsis_args[@]}"
else
    docker run --rm -v "$repo":/src -w /src "$NSIS_IMAGE" sh -c '
        set -e
        apt-get update -qq >/dev/null
        apt-get install -y -qq --no-install-recommends nsis >/dev/null
        owner=$1; shift
        makensis "$@"
        chown "$owner" dist/field-day-commander-server-setup-*.exe
    ' sh "$owner" "${nsis_args[@]}"
fi

log "Built $out"
