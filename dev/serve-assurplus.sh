#!/bin/bash
# Run the Assur Plus website locally: same code and local database as dev/serve.sh, Assur Plus brand.
#   http://localhost:8081   (I'KARANGE stays on http://localhost:8080 with dev/serve.sh)
cd "$(dirname "$0")/.."
eval "$(grep '^export' dev/serve.sh)"
export APP_URL=http://localhost:8081/
# legacy/assurplus/index.php is the subdomain's entry point on the server; here it is the built-in server's router.
exec php -S localhost:8081 legacy/assurplus/index.php
