#!/bin/sh
set -eu

root=$(cd "$(dirname "$0")/.." && pwd)
out=${OUTPUT_DIR:-$root/dist}
. "$root/build/frankenphp.env"
: "${FRANKENPHP_VERSION:?set FRANKENPHP_VERSION in build/frankenphp.env}"
: "${BUILDER_DIGEST:?set BUILDER_DIGEST in build/frankenphp.env}"

case $(uname -m) in
	x86_64|amd64) arch=amd64 ;;
	aarch64|arm64) arch=arm64 ;;
	*) echo "unsupported architecture: $(uname -m)" >&2; exit 1 ;;
esac

mkdir -p "$out"

docker buildx build \
	--file "$root/build/static.Dockerfile" \
	--target binary \
	--build-arg "FRANKENPHP_VERSION=$FRANKENPHP_VERSION" \
	--build-arg "BUILDER_DIGEST=$BUILDER_DIGEST" \
	${PHP_VERSION:+--build-arg "PHP_VERSION=$PHP_VERSION"} \
	${PHP_EXTENSIONS:+--build-arg "PHP_EXTENSIONS=$PHP_EXTENSIONS"} \
	${PHP_EXTENSION_LIBS:+--build-arg "PHP_EXTENSION_LIBS=$PHP_EXTENSION_LIBS"} \
	${MIMALLOC:+--build-arg "MIMALLOC=$MIMALLOC"} \
	${GITHUB_TOKEN:+--secret id=github_token,env=GITHUB_TOKEN} \
	--output "type=local,dest=$out/.build" \
	"$root"

mv "$out/.build/api-to-mcp" "$out/api-to-mcp-linux-$arch"
rmdir "$out/.build"
echo "$out/api-to-mcp-linux-$arch"
