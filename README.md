# Daily Pass

Ежедневная подписка за **5.00 XTS** со списанием со счёта телефона. Сервис, имитатор мобильного оператора и PostgreSQL работают локально. Для запуска нужен Docker с Compose v2.24.4 или новее. Первый запуск скачивает образы и PHP-зависимости.

```bash
docker compose up
```

Команда запускается из корня репозитория. Compose генерирует учётные данные, создаёт БД и запускает миграции. С хоста API сервиса доступен на `http://127.0.0.1:8080`, API имитатора на `http://127.0.0.1:8081`. Каждый отвечает на `GET /health/ready`. Для запуска в фоне и ожидания готовности используйте `docker compose up -d --wait`. Чтобы остановить стенд с сохранением данных, выполните `docker compose down`.

## Проверка с одним Docker

Выполните примеры в **другом терминале** из корня проекта. Эти функции для Bash используют curl и PHP из контейнера. Внутренние адреса отличаются от адресов на хосте. Номер для каждого независимого сценария должен быть новым, чтобы его прежняя подписка и история списаний не влияли на результат.

```bash
api() { docker compose exec -T service curl -fsS "$@"; }
post() { api -H 'Content-Type: application/json' --data "$2" "$1"; }
bill() { docker compose exec -T service php bin/console app:billing:run; }
svc=http://nginx:8080
mock=http://nginx:8081
```

### Подключение, списание, аудит

```bash
post "$svc/subscriptions" '{"msisdn":"tel:1000000011"}'
post "$svc/subscriptions" '{"msisdn":"tel:1000000011"}'
bill
bill
api "$svc/subscriptions?msisdn=tel:1000000011"
api "$svc/billing/payments?msisdn=tel:1000000011"
api "$mock/demo/debits?subscriberId=tel:1000000011"
api "$mock/demo/sms?subscriberId=tel:1000000011"
```

Первое подключение возвращает HTTP 201, второе — 200. После двух проходов биллинга у оператора одна проводка и две SMS (приветствие и квитанция). Сверьте `referenceId` из аудита с полем `reference_id` проводки и текстом квитанции. Аудит по умолчанию показывает текущий день UTC. Для другой даты добавьте `&date=YYYY-MM-DD`.

### Недостаточно денег и постоянная ошибка

```bash
post "$mock/demo/scenarios" '{"subscriberId":"tel:1000000012","results":["E1326","S1000"]}'
post "$svc/subscriptions" '{"msisdn":"tel:1000000012"}'
bill
bill
api "$svc/billing/payments?msisdn=tel:1000000012"
api "$mock/demo/attempts?subscriberId=tel:1000000012"

post "$mock/demo/scenarios" '{"subscriberId":"tel:1000000013","results":["E1308"]}'
post "$svc/subscriptions" '{"msisdn":"tel:1000000013"}'
bill
api "$svc/subscriptions?msisdn=tel:1000000013"
```

Для первого номера ожидаются одна попытка, `RETRY_WAIT` и время `next_attempt_at`. При первом проходе после этого времени оператор вернёт успех с прежним ключом. Второй номер перейдёт в `SUSPENDED`. Проверка интервалов без реального ожидания входит в PHPUnit и использует управляемые часы.

### Повторная доставка вебхука

```bash
event_id=$(post "$mock/demo/events" '{"subscriberId":"tel:1000000014","status":"REGISTERED"}' |
  docker compose exec -T service php -r 'echo json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR)["id"];')
post "$mock/demo/events/$event_id/replay" '{}'
bill
bill
api "$mock/demo/debits?subscriberId=tel:1000000014"
```

Имитатор доставляет оба HTTP-запроса в сервис. Повтор сохраняет исходную метку времени. Ожидается одна проводка.

### Отключение по SMS

```bash
post "$svc/subscriptions" '{"msisdn":"tel:1000000015"}'
post "$mock/demo/mo" '{"sourceAddress":"tel:1000000015","message":"STOP"}'
bill
api "$svc/subscriptions?msisdn=tel:1000000015"
api "$mock/demo/debits?subscriberId=tel:1000000015"
api "$mock/demo/sms?subscriberId=tel:1000000015"
```

Ожидаются `INACTIVE`, пустой список проводок и прощальное SMS. Признак `pending: "UNREGISTER"` означает, что сервис уже запретил списания, но ещё ожидает подтверждения отключения от оператора.

### Неопределённый исход и E1337

Для нового номера задайте сценарий `["E1337"]`. Другой вариант — `["LOST_RESPONSE"]`: имитатор проводит дебет, затем отвечает HTTP 503 без подтверждения платежа. Повтор с исходным ключом получает `E1337`. В обоих случаях квитанция требует подтверждённого `S1000` с совпавшим ключом и непустым `referenceId`; один код дубликата оставляет платёж в `REVIEW`. Журналы имитатора доступны для проверки, сервис их не читает.

## Устройство

- `service/src/Billing/` ведёт дневные платежи и попытки. Блокировки абонентов, переходы подписки и сохранение задания на SMS реализованы в `service/src/Subscription/` и `service/src/Sms/`.
- [Политика биллинга](service/config/packages/billing.yaml) определяет расчётный день UTC, тариф, предел в три попытки и интервалы. После `E1326` это 60 и 240 минут, при технических повторах — 1 и 5 минут. `E1318` также устанавливает паузу для всего приложения.
- `platform-mock/` содержит собственные миграции, обработчики API оператора и маршруты `/demo/*`. Приложения используют Symfony 7.4 (компоненты), PHP 8.4-FPM и Doctrine DBAL. Конструкторы получают зависимости из `service/src/Application.php`. Общий Composer-образ содержит оба приложения, а роль контейнера определяет точку входа, схему и доступные учётные данные.
- Пути к файлам учётных данных можно переопределить через `CARRIER_APPLICATION_ID_FILE`, `CARRIER_PASSWORD_FILE`, `DB_PASSWORD_FILE`, адрес оператора — через `CARRIER_BASE_URL`. По умолчанию используются файлы, созданные при запуске Compose, и локальный имитатор.
- Биллинг запускается вручную для демонстрации. Один вызов команды обрабатывает готовые платежи, ожидающие отключения и очередь SMS. Состояние хранится в PostgreSQL. Именованные тома сохраняются при перезапуске.
- Исходные требования — [ASSIGNMENT_SHORT.md](ASSIGNMENT_SHORT.md), принятые ограничения — [DECISIONS.md](DECISIONS.md).

## Тестирование

```bash
docker compose -p daily-pass-test -f compose.yaml -f compose.test.yaml run --build --rm tests
```

Команда поднимает тестовый Nginx и оба PHP-приложения во внутренней сети, применяет миграции и запускает PHPUnit. Тесты сбрасывают данные в отдельной БД `daily_pass_test`. Для одного сценария передайте команду PHPUnit явно, например `... run --rm tests php vendor/bin/phpunit --filter testInsufficientFundsScheduleAndNoFourthAttempt service/tests`. После проверки тестовые контейнеры можно остановить командой `docker compose -p daily-pass-test -f compose.yaml -f compose.test.yaml down`.
