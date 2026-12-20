# SlimApp release notes

## 2.1.0

SlimApp 2.1 raises the minimum versions of its runtime dependencies while retaining PHP 8.2
support. Applications with older packages locked may need to update Slim, Slim PSR-7, Twig
and OTPHP together. The complete requirements are in [composer.json](../composer.json).

The built-in 404 page now loads Bootstrap 5.3.9 and Bootstrap Icons 1.13.2 with integrity
checks on both stylesheets and the JavaScript bundle. See the [application runtime](application-runtime.md#error-boundary-and-middleware-order).
Contributors can run the same suite with PHPUnit 11, 12 or 13 according to their PHP version.
See the [testing requirements](testing.md#requirements).

Applications upgrading from 2.0.1 also receive the 2.0.2 mail fix. SlimApp requires
PHPMailer 7.5 or later in the 7.x series and preserves Cc and Bcc recipient roles.
Earlier versions placed both in the visible To header. See [MailService](services.md#mailservice).

### Upgrading an application

For applications adopting the 2.1 series, run these commands once the tag is available
from the application's Composer repository.

```bash
composer require 'asu/slim-app:^2.1' --with-all-dependencies --minimal-changes
composer audit --locked
```

Run the application's tests with the updated lockfile before deployment.
