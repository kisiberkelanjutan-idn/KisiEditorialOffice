#!/bin/sh

set -eu

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
REPO_ROOT=$(CDPATH= cd -- "$SCRIPT_DIR/.." && pwd)
MANIFEST="$REPO_ROOT/SHA256SUMS"

abort_deploy() {
    printf '[SECURITY ABORT] %s\n' "$1" >&2
    exit 1
}

verify_htaccess_set() {
    base_dir="$1"
    for ht in \
        ".htaccess" \
        "classes/.htaccess" \
        "js/.htaccess" \
        "locale/.htaccess" \
        "pages/.htaccess" \
        "styles/.htaccess" \
        "templates/.htaccess"
    do
        if [ ! -f "$base_dir/$ht" ]; then
            abort_deploy "File proteksi wajib hilang: $base_dir/$ht"
        fi
        if ! grep -q "Require all denied" "$base_dir/$ht"; then
            abort_deploy "Aturan 'Require all denied' hilang pada: $base_dir/$ht"
        fi
    done
}

verify_manifest_and_hashes() {
    check_dir="$1"
    label="$2"

    if [ ! -f "$MANIFEST" ] || [ ! -s "$MANIFEST" ]; then
        abort_deploy "Manifest integritas SHA256SUMS tidak ditemukan atau kosong."
    fi

    expected_files=$(awk '{print $2}' "$MANIFEST" | LC_ALL=C sort)
    actual_files=$(
        {
            for rf in .htaccess index.php KisiEditorialOfficePlugin.php README.md version.xml; do
                if [ -f "$check_dir/$rf" ]; then
                    printf '%s\n' "$rf"
                fi
            done
            (
                cd "$check_dir" && find classes js locale pages styles templates -type f \
                    ! -name 'desktop.ini' ! -name '.DS_Store' ! -name 'Thumbs.db'
            )
        } | sed 's#^\./##' | LC_ALL=C sort
    )

    if [ "$expected_files" != "$actual_files" ]; then
        printf '[SECURITY ABORT] Daftar file pada %s tidak identik dengan SHA256SUMS!\n' "$label" >&2
        exit 1
    fi

    if command -v sha256sum >/dev/null 2>&1; then
        if ! (cd "$check_dir" && sha256sum -c "$MANIFEST" >/dev/null 2>&1); then
            abort_deploy "Verifikasi checksum SHA-256 GAGAL pada $label!"
        fi
    elif command -v shasum >/dev/null 2>&1; then
        if ! (cd "$check_dir" && shasum -a 256 -c "$MANIFEST" >/dev/null 2>&1); then
            abort_deploy "Verifikasi checksum SHA-256 (shasum) GAGAL pada $label!"
        fi
    else
        abort_deploy "Utilitas verifikasi SHA-256 tidak ditemukan."
    fi
}

if [ "${1:-}" = "--verify-target" ]; then
    TARGET_DIR="${2:-}"
    if [ -z "$TARGET_DIR" ] || [ ! -d "$TARGET_DIR" ]; then
        abort_deploy "Direktori target deploy tidak ditemukan: $TARGET_DIR"
    fi
    verify_htaccess_set "$TARGET_DIR"
    verify_manifest_and_hashes "$TARGET_DIR" "target public_html ($TARGET_DIR)"
    printf '[OK] Integritas pasca-deploy KisiEditorialOffice terverifikasi.\n'
    exit 0
fi

cd "$REPO_ROOT"

verify_htaccess_set "$REPO_ROOT"

unexpected_scripts=$(
    find . -path ./.git -prune -o -type f \( \
        -iname '*.php[0-9]*' -o -iname '*.phtml' -o -iname '*.phar' \
        -o -iname '*.inc' -o -iname '*.pl' -o -iname '*.py' -o -iname '*.cgi' \
        -o -iname '*.exe' -o -iname '*.dll' -o -iname '*.so' -o -iname '*.sh' -o -iname '*.ps1' \
    \) -print | sed 's#^\./##' | grep -vxE 'scripts/verify-deploy\.sh|scripts/update-hashes\.ps1|scripts/sync-git\.ps1' || true
)
if [ -n "$unexpected_scripts" ]; then
    abort_deploy "Ditemukan file skrip/eksekusi di luar whitelist resmi: $unexpected_scripts"
fi

bad_php=$(
    grep -rnE '\b(eval|base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|shell_exec|passthru|proc_open|popen|system|exec|pcntl_exec|assert|create_function|move_uploaded_file)\s*\(' \
        index.php KisiEditorialOfficePlugin.php classes pages || true
)
if [ -n "$bad_php" ]; then
    abort_deploy "Terdeteksi fungsi PHP terlarang/berbahaya: $bad_php"
fi

bad_js=$(
    grep -rnE '\beval\s*\(|new\s+Function\s*\(|\batob\s*\(|document\.write\s*\(' \
        js templates || true
)
if [ -n "$bad_js" ]; then
    abort_deploy "Terdeteksi pola injeksi JS mencurigakan pada js/ atau templates/: $bad_js"
fi

leaked_secrets=$(
    grep -rnE 'USERNAME_CPANEL|ghp_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|BEGIN (RSA |OPENSSH |EC )?PRIVATE KEY|AIzaSy[0-9A-Za-z_-]{20,}' \
        .htaccess index.php KisiEditorialOfficePlugin.php README.md version.xml .cpanel.yml classes js locale pages styles templates || true
)
if [ -n "$leaked_secrets" ]; then
    abort_deploy "Terdeteksi potensi kredensial/token sensitif di dalam file: $leaked_secrets"
fi

verify_manifest_and_hashes "$REPO_ROOT" "repository KisiEditorialOffice"

printf '[OK] Gatekeeper keamanan KisiEditorialOffice LOLOS: SHA-256 valid, 0 file asing, 0 pola webshell.\n'
