# Componenta HTTP Throttle Middleware

PSR-15 middleware для ограничения частоты запросов на основе контрактов и политик [Componenta Rate Limiter](https://github.com/componenta/rate-limiter).

## Установка

```bash
composer require componenta/http-throttle-middleware
```

Требуется 64-битный PHP 8.4 или новее в пределах ограничений зависимостей.

## Использование

```php
use Componenta\Http\Middleware\Throttle\ThrottleMiddleware;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\RateLimiter;

$limiter = new RateLimiter('http', new FixedWindowPolicy(60, 60_000), $backend);
$middleware = new ThrottleMiddleware($limiter, $responseFactory);
```

Хранилище и фабрику PSR-17 предоставляет приложение. Продолжительность политик ядра задаётся в миллисекундах. Для общих квот нескольких процессов используйте атомарное разделяемое хранилище, например [Rate Limiter Redis](https://github.com/componenta/rate-limiter-redis). InMemoryBackend действует только внутри процесса.

По умолчанию ключом служит доверенный атрибут `client_ip` или `REMOTE_ADDR`. [Componenta IP Address](https://github.com/componenta/ip-address) приводит IPv4 и IPv4-mapped IPv6 к одному ключу квоты. Если адрес отсутствует, некорректен или содержит пробелы по краям, применяется общий резервный ключ. Пользовательская функция `keyResolver` возвращает непустой идентификатор, соответствующий контракту ядра.

Для маршрута можно указать настроенный лимитер ядра:

```php
$request = $request->withAttribute(ThrottleMiddleware::ATTR_RATE_LIMIT, $loginLimiter);
```

Для независимых квот используйте разные пространства имён ядра. При отсутствии атрибута или значении null действует лимитер конструктора. Некорректная конфигурация и ошибки ядра не допускают запрос и не инициируют повторное списание.

При допуске выполняется обработчик и добавляются заголовки квоты. При отказе возвращается 429, `Cache-Control: no-store`, заголовки квоты и `Retry-After` с округлением вверх до целых секунд. Персональные заголовки квоты не должны попадать в общий кеш ответов.

Собственных контрактов и реализаций лимитирования в пакете нет. Неатомарный PSR-16 лимитер удалён. Перенос файлового хранилища отслеживается в [плане унификации](docs/rate-limiter-unification.md); ветка не является релизом.

Проверки: `composer check`.
