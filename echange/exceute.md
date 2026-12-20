echo "===== ENSURE CENTRAL DOMAIN ====="
find app -name 'EnsureCentralDomain.php' -exec cat {} \;

echo "===== TRUSTED HOST MIDDLEWARE ====="
find app -name 'ValidateTrustedHost.php' -exec cat {} \;

echo "===== TENANCY CONFIGURATION ====="
sed -n '1,260p' config/tenancy.php
