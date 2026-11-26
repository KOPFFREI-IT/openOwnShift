#!/bin/bash
#
# Build script for the OwnShift deployment packages
# Creates an update package and a package for fresh installs (with setup.php)
# in 05-dist/ for FTP upload. Stops at the first error.
#
# Usage: ./build-dist.sh [description]
# Example: ./build-dist.sh "Release"
#

set -e

# Configuration
PROJECT_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIST_DIR="$PROJECT_ROOT/05-dist"
TIMESTAMP=$(date +"%Y-%m-%d-%H-%M")

# Read the version from api/config/version.php
VERSION=$(grep "define('APP_VERSION'" "$PROJECT_ROOT/api/config/version.php" | sed "s/.*'\([0-9.]*\)'.*/\1/")
if [ -z "$VERSION" ]; then
    VERSION="unknown"
    echo "WARNING: could not read the version from api/config/version.php"
fi

# Optional description as parameter
DESCRIPTION="$1"
if [ -n "$DESCRIPTION" ]; then
    # Spaces to hyphens, remove special characters
    DESCRIPTION=$(echo "$DESCRIPTION" | tr ' ' '-' | tr -cd '[:alnum:]-_')
    PACKAGE_NAME="OwnShift-v$VERSION-$TIMESTAMP-$DESCRIPTION"
else
    PACKAGE_NAME="OwnShift-v$VERSION-$TIMESTAMP"
fi
PACKAGE_DIR="$DIST_DIR/$PACKAGE_NAME"
if [ -e "$PACKAGE_DIR" ] || [ -e "$PACKAGE_DIR-fresh-install" ]; then
    echo "Package $PACKAGE_NAME already exists. Wait a minute or remove the folder." >&2
    exit 1
fi

echo "================================================"
echo "  OwnShift package builder"
echo "================================================"
echo ""
echo "Project root: $PROJECT_ROOT"
echo "Version:      $VERSION"
echo "Package:      $PACKAGE_NAME"
echo ""

# Create the dist folder if missing
mkdir -p "$DIST_DIR"

mkdir -p "$PACKAGE_DIR"
mkdir -p "$PACKAGE_DIR/public"
mkdir -p "$PACKAGE_DIR/data"

echo "Copying files..."

# === ROOT FILES ===
cp "$PROJECT_ROOT/.htaccess" "$PACKAGE_DIR/"

# === PUBLIC FOLDER (web root) ===
echo "  -> public/"
cp "$PROJECT_ROOT/public/.htaccess" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/api.php" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/app.js" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/auth.js" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/index.php" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/login.html" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/change-password.html" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/reset-password.html" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/update.html" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/update.js" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/style.css" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/employee.html" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/display.html" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/woche.html" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/robots.txt" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/favicon.php" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/texte.php" "$PACKAGE_DIR/public/"
cp "$PROJECT_ROOT/public/favicon.svg" "$PACKAGE_DIR/public/"

# public/css
echo "  -> public/css/"
cp -r "$PROJECT_ROOT/public/css" "$PACKAGE_DIR/public/"

# public/html
echo "  -> public/html/"
cp -r "$PROJECT_ROOT/public/html" "$PACKAGE_DIR/public/"

# public/js
echo "  -> public/js/"
cp -r "$PROJECT_ROOT/public/js" "$PACKAGE_DIR/public/"

# public/uploads (empty folder for the logo etc.)
echo "  -> public/uploads/"
mkdir -p "$PACKAGE_DIR/public/uploads/logo"
# Ship the execution block for uploads (defense in depth)
cp "$PROJECT_ROOT/public/uploads/.htaccess" "$PACKAGE_DIR/public/uploads/"

# === DATA FOLDER (database) ===
echo "  -> data/"
mkdir -p "$PACKAGE_DIR/data/backups"
cp "$PROJECT_ROOT/data/.htaccess" "$PACKAGE_DIR/data/"
# Check file for the warning about an exposed data directory (js/services/verzeichnisschutz.js)
cp "$PROJECT_ROOT/data/schutz-pruefung.txt" "$PACKAGE_DIR/data/"
# The database is NOT copied, the installation creates it

# === LICENSE AND THIRD-PARTY NOTICES ===
# The AGPL requires passing on the license text with every copy; the licenses
# of the bundled libraries travel with lib/ and public/js/lib/.
echo "  -> LICENSE, THIRD_PARTY_NOTICES.md"
cp "$PROJECT_ROOT/LICENSE" "$PACKAGE_DIR/"
cp "$PROJECT_ROOT/THIRD_PARTY_NOTICES.md" "$PACKAGE_DIR/"

# === DOCUMENTATION ===
# Operator handbook and user handbook (German) travel with the package; the
# folder is blocked from the web like the others. The README stays in the
# repository: its links and screenshots point into it.
echo "  -> docs/"
mkdir -p "$PACKAGE_DIR/docs"
cp "$PROJECT_ROOT/BETREIBERHANDBUCH.md" "$PACKAGE_DIR/docs/"
cp "$PROJECT_ROOT/03-docs/HANDBUCH.md" "$PACKAGE_DIR/docs/"
# No web access, even without mod_rewrite (in addition to the block in the main directory)
printf '%s\n' "Require all denied" > "$PACKAGE_DIR/docs/.htaccess"

# === API FOLDER ===
echo "  -> api/"
cp -r "$PROJECT_ROOT/api" "$PACKAGE_DIR/"

# === LIB FOLDER ===
echo "  -> lib/"
cp -r "$PROJECT_ROOT/lib" "$PACKAGE_DIR/"

# === MIGRATIONS FOLDER ===
# Completely, migrations/local/ included: the operator's own migrations belong to the package
echo "  -> migrations/"
cp -r "$PROJECT_ROOT/migrations" "$PACKAGE_DIR/"

# === EXPORTS FOLDER ===
echo "  -> exports/"
mkdir -p "$PACKAGE_DIR/exports"
# PHP files (export scripts)
for phpfile in "$PROJECT_ROOT/exports/"*.php; do
    if [ -f "$phpfile" ]; then
        cp "$phpfile" "$PACKAGE_DIR/exports/"
    fi
done
# README
if [ -f "$PROJECT_ROOT/exports/README.md" ]; then
    cp "$PROJECT_ROOT/exports/README.md" "$PACKAGE_DIR/exports/"
fi
cp "$PROJECT_ROOT/exports/.htaccess" "$PACKAGE_DIR/exports/"

# === LOGS FOLDER (empty) ===
echo "  -> logs/"
mkdir -p "$PACKAGE_DIR/logs"
cp "$PROJECT_ROOT/logs/.htaccess" "$PACKAGE_DIR/logs/"

# === CLEANUP ===
echo ""
echo "Cleaning up..."

# Remove .DS_Store
find "$PACKAGE_DIR" -name ".DS_Store" -delete 2>/dev/null

# Remove a copied .git folder
find "$PACKAGE_DIR" -name ".git" -type d -exec rm -rf {} + 2>/dev/null

# Remove backup files
find "$PACKAGE_DIR" -name "*.bak" -delete 2>/dev/null
find "$PACKAGE_DIR" -name "*.bak2" -delete 2>/dev/null
find "$PACKAGE_DIR" -name "*.backup" -delete 2>/dev/null
find "$PACKAGE_DIR" -name "*-BACKUP*" -delete 2>/dev/null

# Remove test files
find "$PACKAGE_DIR" -name "test-*.html" -delete 2>/dev/null


# === STATISTICS ===
echo ""
echo "================================================"
echo "  Package built: $PACKAGE_NAME"
echo "================================================"
echo ""
FILE_COUNT=$(find "$PACKAGE_DIR" -type f | wc -l | tr -d ' ')
DIR_COUNT=$(find "$PACKAGE_DIR" -type d | wc -l | tr -d ' ')
SIZE=$(du -sh "$PACKAGE_DIR" | cut -f1)
echo "Files:       $FILE_COUNT"
echo "Directories: $DIR_COUNT"
echo "Size:        $SIZE"
echo ""
echo "Path: $PACKAGE_DIR"
echo ""

# === FRESH INSTALL PACKAGE ===
FRESH_DIR="$DIST_DIR/$PACKAGE_NAME-fresh-install"
echo "Building the fresh-install package..."

# Copy the main package
# Ship no databases (local leftovers, e.g. empty files from test calls)
find "$PACKAGE_DIR" \( -name '*.db' -o -name '*.db-wal' -o -name '*.db-shm' -o -name '*.sqlite' \) -delete

cp -r "$PACKAGE_DIR" "$FRESH_DIR"

# Add setup.php to public/ (must be reachable from the web)
cp "$PROJECT_ROOT/tools/setup.php" "$FRESH_DIR/public/"

# Restrictive permissions for the data folder (setup creates the database)
chmod 700 "$FRESH_DIR/data"
chmod 700 "$PACKAGE_DIR/data"

echo ""
echo "================================================"
echo "  Packages built:"
echo "================================================"
echo ""
echo "Update package:     $PACKAGE_DIR"
echo "Fresh install:      $FRESH_DIR"
echo ""
echo "Update:        for existing installations (without setup.php)"
echo "Fresh install: for new installations (with setup.php)"
echo ""
echo "Upload into the web directory: the .htaccess in the main directory redirects into public/"
echo "and blocks everything else (Apache with mod_rewrite)."
echo ""
