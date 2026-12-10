# Contributing

1. `composer install`
2. Never edit `src/Resources/*` or `src/Generated/*` by hand. Update `spec/openapi.json` (copy it from
   `https://api.restorehub.net/api/v1/openapi.json`) and run `php bin/generate.php`. Commit both.
3. `vendor/bin/phpunit` and `vendor/bin/phpstan analyse` must pass. Tests use mocked HTTP only.
4. Add a line to `CHANGELOG.md` under "Unreleased".
5. Open a pull request against `main`.
