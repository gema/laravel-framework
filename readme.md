# GemaDigital Laravel Framework

<a href="https://packagist.org/packages/gemadigital/framework" title="Latest Version on Packagist"><img src="https://img.shields.io/packagist/v/gemadigital/framework.svg?style=flat-square"></a>
<a href="https://packagist.org/packages/gemadigital/framework" title="Total Downloads"><img src="https://img.shields.io/packagist/dt/gemadigital/framework.svg?style=flat-square"></a>
<a href="https://github.com/the-whole-fruit/manifesto"><img src="https://img.shields.io/badge/writing%20standard-the%20whole%20fruit-brightgreen" title="We believe writing good code is not only about writing good code. It’s also about the words around it. We aims to deliver both: code and words."></a>

GemaDigital Laravel Framework

## Comands

Install the project
``` bash
$ php artisan install
```

Run the project (using env information)
``` bash
$ php artisan run
```

Packages a ready for production zip
``` bash
$ php artisan package
```

Publishes the framework assets
``` bash
$ php artisan publish
```

Sends a test mail with the default mailer, or another one with `--mailer`
``` bash
$ php artisan mail:test email@example.com
$ php artisan mail:test email@example.com --mailer=microsoft-graph
```

The Admin Actions also have a button for it, with the default mailer, that asks for the address and suggests the admin's own.

Sends a test error to the dashboard and says what it answered (see [Errors to a dashboard](#errors-to-a-dashboard))
``` bash
$ php artisan errors:test
```

## Admin Actions

Buttons for admins, on the `admin/actions` page (in the user menu) or wherever `@include('gemadigital::admin.actions_buttons')` puts them, such as the dashboard:
- Clear cache: `php artisan optimize:clear`, then `php artisan optimize`
- Test mail: asks for the address and runs `mail:test`
- Enable or Disable maintenance, by the state

Clearing the cache caches the config, events, routes and views again, except with `APP_ENV=local`, where they would hide the changes made meanwhile. When `optimize` fails, the cache stays cleared and the message says why. Enabling maintenance asks first. The site goes down for everyone but the admin who clicked: their browser gets Laravel's bypass cookie, valid for 12 hours, to keep using the site and turn it off. Without that cookie, only `php artisan up` brings the site back.

## Mail through Microsoft Graph

Sends mail with the Microsoft Graph API instead of SMTP. The framework adds the `microsoft-graph` mailer to the app's mail config, so `config/mail.php` doesn't change. Set in `.env`
```
MAIL_MAILER=microsoft-graph
MICROSOFT_GRAPH_TENANT_ID=
MICROSOFT_GRAPH_CLIENT_ID=
MICROSOFT_GRAPH_CLIENT_SECRET=
# Optional: mailbox that sends, defaults to MAIL_FROM_ADDRESS
MICROSOFT_GRAPH_SENDER=
```

When the `MICROSOFT_GRAPH_*` keys are empty, the `AZURE_*` ones of the Azure login are used. A `microsoft-graph` mailer in the app's `config/mail.php` overrides these values. The Entra ID app needs the `Mail.Send` application permission, restricted to the sending mailbox. Each message goes in a single request, so attachments are limited to about 3 MB.

`php artisan mail:test email@example.com --mailer=microsoft-graph` tries it before `MAIL_MAILER` changes.

## Errors to a dashboard

What an app logs as `error`, `critical`, `alert` or `emergency`, the exceptions included, can also go to a dashboard, with no change to the app nor to its log channels. It starts when the server has the dashboard's URL and key, for all of its sites, in `/etc/gemadigital/logs.json`, which PHP must be able to read
``` json
{"url": "https://dashboard.example.com/api/errors", "key": "the dashboard's key"}
```

`php artisan errors:test` tries it, and `errors` in the JSON of `/vitals` says whether the site is sending. The `local` and `testing` environments never do. Optional, in `.env`
```
# Keeps the errors of this site out of the dashboard
LOG_DASHBOARD=false
# Only for sites on servers without the file
LOG_DASHBOARD_URL=
LOG_DASHBOARD_KEY=
```

Each error has its message and class, where it was in the app's code, the calls that led there, the simple values of its context, and the host, method and route pattern of the request, or the job or command. It never has the request's body, headers, cookies, user or real URL, nor the arguments of the functions. Queries go without their values. Emails, tokens, passwords, IPs and numbers with 9 digits or more become `***`, and so does what is under keys such as `name`, `phone` or `address`. Nothing tells someone's name in the middle of a sentence, so keep it out of the messages.

The errors wait until the response is out, or for the next minute in long commands and queue workers. The ones that repeat go the 1st, 2nd, 4th, 8th... time in each minute, with how many there were. The site doesn't notice a dashboard that is down: it gives up after 2 seconds, and waits 5 minutes before trying again. That is with PHP-FPM; other servers may only close the connection after those 2 seconds.

The dashboard gets a `POST` with the key as the bearer token, up to 20 errors in 256 KB, and answers with any 2xx
``` json
{
    "v": 1, "app": "Shop", "url": "https://shop.example.com", "env": "production",
    "site": "shop.example.com", "server": "web-1", "php": "8.4.12", "laravel": "13.48.0",
    "errors": [{
        "level": "error", "count": 4, "class": "RuntimeException", "message": "Could not charge ***",
        "file": "app/Services/Orders.php", "line": 88, "function": "App\\Services\\Orders::create",
        "trace": [{"file": "app/Services/Orders.php", "line": 88, "function": "App\\Services\\Orders::create"}],
        "context": {"order": 123},
        "host": "shop.example.com", "method": "POST", "route": "orders/{order}", "job": null, "command": null
    }]
}
```

The framework also keeps Discord from breaking what was logging. The channels of `marvinlabs/laravel-discord-logger` always ignore their own exceptions, and give up after 5 seconds.

## Avatar

With the `HasAvatar` trait in the `User` model, `$user->avatar_url` is the avatar to show: the uploaded one (the `avatar` column), then the photo of the Microsoft login, then the one of the Google login, then Gravatar. Backpack shows it with `'avatar_type' => 'avatar_url'` in `config/backpack/base.php`, and the Gravatar uses its `gravatar_fallback`.
``` php
use GemaDigital\Models\Traits\HasAvatar;

class User extends Authenticatable
{
    use HasAvatar;
```

The Microsoft and Google logins don't touch the `avatar` column: each photo goes in `socialite.{driver}.avatar`. Older logins copied the Google photo into `avatar`; the next login clears that copy, and an avatar that isn't one of the logins' photos stays.

Microsoft has no public URL for the profile photo: Graph only gives it with a token. So the Microsoft login reads the 96x96 photo with the user's own token (`User.Read`, which the login already asks for) and saves it as a data URI, of about 4 to 6 KB. It needs no other permission, and it changes only on the next login, like Google's.

## Login by email code

Logs in to the admin panel without passwords. Set in `.env`
```
MAGIC_LINK_LOGIN=true
```

The login form asks only for the email and sends it a 6-digit code, typed in 6 boxes in the same browser; pasting it, or the phone filling it in, works too. The email also has a button to log in with one click: in the browser that asked for the code it logs in right away, in any other only after a click on its page, so mail scanners that open links don't use it up. The code and the button last 15 minutes and work once; using one drops the other, and asking again drops both. A code stops working after 5 wrong tries. Backpack's password login, registration form and password reset go away; the Microsoft and Google buttons stay. My Account loses its password fields: the name can still change, but the email is the login and becomes read-only, since Backpack only changes it with the current password. An admin changes it in the users list, which has no password fields either: new users get a random password, as on a first login. The framework's views replace the theme's `auth/login/inc/form` and `my_account`, the app's own copies included.

The first login with a new email asks for the name and creates the account without admin permission, and only while registration is open (`REGISTRATION_OPEN` or `BACKPACK_REGISTRATION_OPEN`). Codes and links are kept, hashed, in the app's cache, with at most 3 codes per email and 20 per IP every 10 minutes. The button's link uses the request's host only when it is `APP_URL`'s domain or a subdomain of it, otherwise `APP_URL`. The framework also translates to Portuguese the greeting, sign-off and footer of Laravel's emails, unless the app's `lang/pt.json` has them.

The login follows the routes in use: after changing `MAGIC_LINK_LOGIN`, rebuild or clear the route cache (`php artisan route:clear`), as until then the old login stays whole.

When mail is down, this prints a link
```
$ php artisan auth:magic-link email@example.com
```

## Installation

Via Composer

``` bash
$ composer require gemadigital/framework
```

## Credits

- [António Almeida][link-author]

## License

Please see the [license file](license.md) for more information.

[link-author]: https://github.com/promatik
