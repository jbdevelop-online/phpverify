# Laravel and Symfony

The framework commands take the options, configuration and reports of the [standalone command](usage.md). Paths are relative to the application.

| Framework | Tested with |
| --- | --- |
| Laravel 12, 13 | PHP 8.3, 8.4 |
| Symfony 6.4, 7.4 | PHP 8.3, 8.4 |
| Symfony 8.2 | PHP 8.4 |

## Laravel

Register the provider in `App\Providers\AppServiceProvider`. It is not discovered automatically.

```php
use PHPVerify\Bridge\Laravel\PHPVerifyServiceProvider;

public function register(): void
{
    if ($this->app->environment('local', 'testing') && class_exists(PHPVerifyServiceProvider::class)) {
        $this->app->register(PHPVerifyServiceProvider::class);
    }
}
```

```bash
php artisan phpverify:verify app/Domain
php artisan phpverify:generate-tests app/Domain
```

## Symfony

Enable the bundle in `config/bundles.php`:

```php
return [
    // ...
    PHPVerify\Bridge\Symfony\PHPVerifyBundle::class => ['dev' => true, 'test' => true],
];
```

```bash
php bin/console phpverify:verify src/Domain
php bin/console phpverify:generate-tests src/Domain
```

Set `PHPVERIFY_Z3` in the process environment; Symfony's `.env` files do not set it for the solver.

## Production

Annotated code runs without PHPVerify installed, so `composer install --no-dev` is safe with the registrations above. Run Symfony with `APP_ENV=prod` in that case.

Validation rules and constraints of the frameworks are not assumed to have been enforced. State what a function needs with `#[Requires]`.
