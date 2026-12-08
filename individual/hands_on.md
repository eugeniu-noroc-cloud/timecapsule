# Hands-on. Обработка заказов без кода с AWS Step Functions

## Цель

Собрать рабочий процесс (workflow) обработки заказа из нескольких шагов, не написав ни одной Lambda-функции: Step Functions сам проверит входные данные, сохранит заказ в DynamoDB, уведомит менеджера о крупном заказе через SNS и обработает ошибки. Затем проверить, что будет при неверных данных и при нехватке прав.

```mermaid
flowchart LR
    U["Пользователь / AWS CLI"] -- "StartExecution" --> SF(["Step Functions<br/>ind-order-workflow"])
    SF -- "PutItem" --> DB[("DynamoDB<br/>ind-orders")]
    SF -- "Publish" --> T(["SNS<br/>ind-orders-alerts"])
    T --> E["Почта менеджера"]
```

## Что нужно перед началом

- Аккаунт AWS, вход под IAM-пользователем (не root), бюджет ZeroSpend включён.
- Регион **eu-north-1 (Stockholm)**; все ресурсы создаются в нём.
- Почтовый ящик для уведомлений.
- Для проверки из командной строки — AWS CLI (необязательно, всё можно сделать в консоли).

Все ресурсы называются с префиксом `ind-` и получают теги `Project=timecapsule`, `Owner=<ваш nickname>`, `Lab=individual`.

**Стоимость:** Standard workflow — $0,025 за 1 000 переходов между состояниями, первые 4 000 переходов в месяц бесплатны. Одно выполнение этого процесса — 6–7 переходов, вся практика укладывается в бесплатный уровень. DynamoDB On-demand и почта SNS при таком числе запросов стоят доли цента. Почасовых ресурсов нет.

## Шаг 1. Таблица заказов

1. Откройте **DynamoDB → Tables → Create table**.
2. Table name: `ind-orders`, Partition key: `orderId` (String).
3. Table settings: **Customize settings** → Capacity mode: **On-demand**.
4. Добавьте теги и нажмите **Create table**.

## Шаг 2. Тема для уведомлений

1. Откройте **SNS → Topics → Create topic**, тип **Standard**, имя `ind-orders-alerts`, теги.
2. В теме: **Create subscription** → Protocol **Email** → свой адрес.
3. Подтвердите подписку по ссылке из письма. Подписка должна перейти в состояние **Confirmed**.
4. Скопируйте ARN темы.

## Шаг 3. Роль для рабочего процесса

Step Functions вызывает DynamoDB и SNS от имени роли. Ключи доступа не нужны.

1. **IAM → Roles → Create role → Custom trust policy**:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Principal": { "Service": "states.amazonaws.com" },
      "Action": "sts:AssumeRole"
    }
  ]
}
```

2. Без прикреплённых политик нажмите **Next**, имя роли `ind-order-workflow-role`, теги, **Create role**.
3. Откройте роль → **Add permissions → Create inline policy → JSON**, имя `ind-order-workflow-access`. Подставьте номер своего аккаунта и ARN темы:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "SaveOrders",
      "Effect": "Allow",
      "Action": "dynamodb:PutItem",
      "Resource": "arn:aws:dynamodb:eu-north-1:<account-id>:table/ind-orders"
    },
    {
      "Sid": "NotifyManager",
      "Effect": "Allow",
      "Action": "sns:Publish",
      "Resource": "<ARN темы ind-orders-alerts>"
    }
  ]
}
```

Роль получает ровно два действия для двух конкретных ресурсов.

## Шаг 4. Рабочий процесс

1. Откройте **Step Functions → State machines → Create state machine → Create from blank**.
2. Имя `ind-order-workflow`, тип **Standard**.
3. Перейдите на вкладку **Code** и вставьте определение, заменив `<ARN темы>` своим ARN:

```json
{
  "Comment": "Order processing without code",
  "QueryLanguage": "JSONPath",
  "StartAt": "ValidateOrder",
  "States": {
    "ValidateOrder": {
      "Type": "Choice",
      "Choices": [
        {
          "And": [
            { "Variable": "$.orderId", "IsPresent": true },
            { "Variable": "$.email", "IsPresent": true },
            { "Variable": "$.total", "IsNumeric": true }
          ],
          "Next": "SaveOrder"
        }
      ],
      "Default": "InvalidOrder"
    },
    "InvalidOrder": {
      "Type": "Fail",
      "Error": "InvalidOrder",
      "Cause": "orderId, email or numeric total is missing"
    },
    "SaveOrder": {
      "Type": "Task",
      "Resource": "arn:aws:states:::dynamodb:putItem",
      "Parameters": {
        "TableName": "ind-orders",
        "Item": {
          "orderId": { "S.$": "$.orderId" },
          "email": { "S.$": "$.email" },
          "total": { "N.$": "States.Format('{}', $.total)" }
        }
      },
      "ResultPath": null,
      "Retry": [
        {
          "ErrorEquals": ["DynamoDB.ProvisionedThroughputExceededException", "States.Timeout"],
          "IntervalSeconds": 2,
          "MaxAttempts": 3,
          "BackoffRate": 2
        }
      ],
      "Catch": [
        { "ErrorEquals": ["States.ALL"], "ResultPath": "$.error", "Next": "NotifyFailure" }
      ],
      "Next": "IsLargeOrder"
    },
    "IsLargeOrder": {
      "Type": "Choice",
      "Choices": [
        { "Variable": "$.total", "NumericGreaterThan": 100, "Next": "NotifyManager" }
      ],
      "Default": "Done"
    },
    "NotifyManager": {
      "Type": "Task",
      "Resource": "arn:aws:states:::sns:publish",
      "Parameters": {
        "TopicArn": "<ARN темы>",
        "Subject": "Large order",
        "Message.$": "States.Format('Large order {} for {} EUR from {}', $.orderId, $.total, $.email)"
      },
      "ResultPath": null,
      "Next": "Done"
    },
    "NotifyFailure": {
      "Type": "Task",
      "Resource": "arn:aws:states:::sns:publish",
      "Parameters": {
        "TopicArn": "<ARN темы>",
        "Subject": "Order failed",
        "Message.$": "States.Format('Order {} was not saved: {}', $.orderId, $.error.Error)"
      },
      "ResultPath": null,
      "Next": "OrderFailed"
    },
    "OrderFailed": {
      "Type": "Fail",
      "Error": "SaveFailed",
      "Cause": "Order could not be saved"
    },
    "Done": { "Type": "Succeed" }
  }
}
```

4. На вкладке **Config** → Permissions: **Choose an existing role** → `ind-order-workflow-role`. Добавьте теги.
5. Нажмите **Create**. На вкладке **Design** виден граф процесса.

Что делают состояния:

| Состояние | Тип | Что делает |
|---|---|---|
| `ValidateOrder` | Choice | Проверяет, что в заказе есть `orderId`, `email` и числовой `total` |
| `InvalidOrder` | Fail | Завершает выполнение с ошибкой `InvalidOrder` |
| `SaveOrder` | Task (DynamoDB PutItem) | Сохраняет заказ; повторяет временные ошибки, остальные ловит `Catch` |
| `IsLargeOrder` | Choice | Заказ больше 100 — уведомить менеджера |
| `NotifyManager` | Task (SNS Publish) | Письмо о крупном заказе |
| `NotifyFailure` | Task (SNS Publish) | Письмо о заказе, который не удалось сохранить |
| `OrderFailed` / `Done` | Fail / Succeed | Итог выполнения |

## Шаг 5. Запуск

В консоли: **Start execution**, вставьте входные данные. Или из CLI:

```bash
SFN=arn:aws:states:eu-north-1:<account-id>:stateMachine:ind-order-workflow
aws stepfunctions start-execution --state-machine-arn $SFN \
  --input '{"orderId": "o-1", "email": "buyer@example.com", "total": 35}'
aws stepfunctions start-execution --state-machine-arn $SFN \
  --input '{"orderId": "o-2", "email": "buyer@example.com", "total": 250}'
```

## Проверка результата

- Выполнение `o-1`: зелёный путь `ValidateOrder → SaveOrder → IsLargeOrder → Done`, статус **Succeeded**.
- Выполнение `o-2`: путь проходит через `NotifyManager`, на почту приходит письмо *Large order o-2 for 250 EUR*.
- **DynamoDB → ind-orders → Explore table items**: в таблице заказы `o-1` и `o-2`.
- На вкладке **Events** выполнения видны вход и выход каждого состояния.
- Список **Executions** в консоли не обновляется сам: после запуска из CLI нажмите кнопку обновления.

## Что будет, если…

**…входные данные неверны.** Запустите:

```json
{"orderId": "o-3", "total": "abc"}
```

Ожидаемо: выполнение останавливается на `ValidateOrder` и уходит в `InvalidOrder`, статус **Failed**, ошибка `InvalidOrder`. Заказ не записывается в таблицу, DynamoDB и SNS не вызываются.

**…у роли не хватает прав.** В политике `ind-order-workflow-access` удалите блок `SaveOrders` (действие `dynamodb:PutItem`), подождите полминуты и запустите:

```json
{"orderId": "o-4", "email": "buyer@example.com", "total": 20}
```

Ожидаемо: `SaveOrder` получает от DynamoDB ошибку `DynamoDB.AmazonDynamoDBException` с кодом `AccessDeniedException` (в поле `Cause`: «...is not authorized to perform: dynamodb:PutItem»). Эта ошибка не входит в `Retry`, поэтому `Catch` сразу переводит выполнение в `NotifyFailure`: на почту приходит письмо *Order o-4 was not saved: DynamoDB.AmazonDynamoDBException*, выполнение завершается `OrderFailed`. Верните блок `SaveOrders` в политику, подождите полминуты и запустите тот же заказ ещё раз (в CLI — с другим именем выполнения, например `--name o-4-retry`, потому что имя выполнения должно быть уникальным) — он пройдёт успешно.

## Удаление ресурсов

1. **Step Functions** → `ind-order-workflow` → **Delete**.
2. **DynamoDB** → `ind-orders` → **Delete**.
3. **SNS** → тема `ind-orders-alerts` → **Delete** (подписка удалится вместе с ней).
4. **IAM** → роль `ind-order-workflow-role` → **Delete**.
5. Проверьте **Resource Groups & Tag Editor** с тегом `Lab = individual`: ресурсов не должно остаться.

## Источник

Практика основана на руководстве [Call AWS services from a Step Functions workflow](https://docs.aws.amazon.com/step-functions/latest/dg/integrate-optimized.html) и разделе [Handling errors in Step Functions workflows](https://docs.aws.amazon.com/step-functions/latest/dg/concepts-error-handling.html). Сценарий (обработка заказов, проверка входных данных, ветвление по сумме, уведомление об ошибке сохранения) и проверки составлены самостоятельно.
