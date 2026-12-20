echo "===== ENSURE CENTRAL DOMAIN ====="
find app -name 'EnsureCentralDomain.php' -exec cat {} \;

echo "===== TRUSTED HOST MIDDLEWARE ====="
find app -name 'ValidateTrustedHost.php' -exec cat {} \;

echo "===== TENANCY CONFIGURATION ====="
sed -n '1,260p' config/tenancy.php






echo "===== CENTRAL DOMAIN REFERENCES ====="
grep -RInE "central_domains|central_domain|TENANT_BASE_DOMAIN|EnsureCentralDomain|ValidateTrustedHost" \
    app config bootstrap routes \
    --exclude-dir=vendor 2>/dev/null








echo "===== FILAMENT PROVIDERS ====="
find app/Providers/Filament -maxdepth 2 -type f -name '*.php' -print
