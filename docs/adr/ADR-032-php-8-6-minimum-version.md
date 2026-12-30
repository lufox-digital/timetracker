# ADR-032: PHP 8.6 as the Minimum Version

**Status:** Accepted — 2026-12-30
**Relates to:** [ADR-015](ADR-015-php-8-5-symfony-8-upgrade.md) (its PHP version is superseded here, its Symfony decision stays)

## Context

The images, CI and the Composer platform (`config.platform.php`) run PHP 8.6, and so does every test. `require.php` still allowed 8.5, a version that no job tests. The README already names PHP 8.6 as the requirement for an installation without the image.

The image build, CI and the README passed `--ignore-platform-req=php`, because `laminas/laminas-ldap` 2.20.0 does not allow PHP 8.6. That flag also weakens the check that Composer generates in `vendor/composer/platform_check.php`: it accepted every PHP from 8.3 on.

## Decision

- `require.php` is `^8.6`.
- Install commands pass `--ignore-platform-req=php+`. It ignores upper bounds only: laminas-ldap still installs, and the generated check refuses a PHP older than 8.6.
- Rector uses its PHP 8.6 set. PHPStan takes the version from `composer.json`. PHP-CS-Fixer has no 8.6 set yet and keeps the one for 8.5.

## Consequences

- The version that is declared is the version that is tested.
- Code can use the syntax of PHP 8.6, not only the functions that `symfony/polyfill-php86` provides.
- An installation without the image needs PHP 8.6 before the update. Debian and Ubuntu do not ship it in their stable releases; the official Docker image or a third-party repository does.
- `php+` goes away once laminas-ldap allows PHP 8.6.
