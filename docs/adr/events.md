# События TimeCapsule

Все события публикуются в тему SNS `timecapsule-dev-events` (eu-north-1).

## capsule.sealed

**Издатель:** сервер приложения, при запечатывании капсулы (`POST /capsules`).  
**Получатель:** очередь `timecapsule-dev-mail` → Lambda-функция `timecapsule-dev-mailer`.

**Атрибуты сообщения SNS** (по ним работает политика фильтрации подписки очереди):

| Атрибут | Тип | Значение |
|---|---|---|
| `type` | String | `capsule.sealed` |

**Тело сообщения** (JSON):

```json
{
  "type": "capsule.sealed",
  "version": 1,
  "event_id": "5b0f3c2e-8d1a-4c7e-9f0b-2a6e1d4c9b31",
  "occurred_at": "2026-11-25T10:15:30Z",
  "capsule_id": 42,
  "user_id": 7,
  "recipient_email": "friend@example.com",
  "title": "Letter to future me",
  "open_at": "2027-01-01T00:00:00Z"
}
```

| Поле | Описание |
|---|---|
| `type` | Тип события, дублирует атрибут для получателей, которые читают только тело |
| `version` | Версия формата; при несовместимых изменениях увеличивается |
| `event_id` | UUID события; ключ защиты от повторов (уникальный индекс в `notifications`) |
| `occurred_at` | Время запечатывания, UTC, ISO 8601 |
| `capsule_id` | Идентификатор капсулы в базе |
| `user_id` | Владелец капсулы |
| `recipient_email` | Кому предназначено уведомление (получатель капсулы или владелец) |
| `title` | Название капсулы для текста уведомления |
| `open_at` | Время открытия капсулы, UTC |

**Не передаются:** текст капсулы, вложения и ссылки на них, хеши паролей, данные сессии. Событие видят все подписчики темы, оно хранится в очередях, DLQ и журналах; при необходимости получатель читает остальное из базы по `capsule_id`.

## Запись о вызове timecapsule-dev-opener (капсулы открыты)

**Издатель:** служба Lambda, назначение On success для асинхронных вызовов `timecapsule-dev-opener` (расписание раз в минуту).  
**Получатель:** почтовая подписка с политикой фильтрации по телу сообщения (FilterPolicyScope = MessageBody):

```json
{ "responsePayload": { "count": [ { "numeric": [">", 0] } ] } }
```

Атрибутов сообщения нет, поэтому в очередь писем (фильтр по атрибуту `type`) запись не попадает.

**Тело сообщения** — запись о вызове Lambda; поле `responsePayload` содержит то, что вернула функция:

```json
{
  "version": "1.0",
  "timestamp": "2026-11-25T10:20:01.123Z",
  "requestContext": {
    "requestId": "c6af9ac6-7b61-11e6-9a41-93e812345678",
    "functionArn": "arn:aws:lambda:eu-north-1:<account-id>:function:timecapsule-dev-opener:$LATEST",
    "condition": "Success",
    "approximateInvokeCount": 1
  },
  "requestPayload": { "...": "событие EventBridge Scheduler" },
  "responseContext": { "statusCode": 200, "executedVersion": "$LATEST" },
  "responsePayload": {
    "type": "capsules.opened",
    "version": 1,
    "opened_at": "2026-11-25T10:20:00Z",
    "count": 1,
    "capsules": [
      { "capsule_id": 42, "title": "Letter to future me", "user_id": 7 }
    ]
  }
}
```

| Поле `responsePayload` | Описание |
|---|---|
| `type` | `capsules.opened` |
| `version` | Версия формата |
| `opened_at` | Время запуска, UTC |
| `count` | Сколько капсул открыто; 0 — письмо не отправляется (фильтр) |
| `capsules` | Открытые капсулы: идентификатор, название, владелец |
