# Лабораторная работа №6. Масштабирование и балансировка нагрузки. Elastic Load Balancing, Amazon EC2 Auto Scaling

| | |
|---|---|
| **Студент** | Noroc Eugeniu |
| **Группа** | IA2404 |
| **Специальность** | Informatică aplicată |
| **Уровень** | Продвинутый |
| **Регион AWS** | eu-north-1 (Stockholm) |
| **Репозиторий** | https://github.com/eugeniu-noroc-cloud/timecapsule |

> Работа выполнялась в регионе **eu-north-1 (Stockholm)** вместо eu-central-1, как и ЛР2–ЛР5: в этом регионе находятся сеть, база RDS, бакет S3 и роль сервера. Зоны доступности eu-north-1a и eu-north-1b используются вместо eu-central-1a и eu-central-1b.

Ресурсы Части 1 названы с префиксом `lab6-`, ресурсы Части 2 — по соглашению `timecapsule-dev-*`. Все ресурсы имеют теги `Name`, `Project=timecapsule`, `Environment=dev`, `Owner=eugeniu-noroc-cloud`, `Lab=lab6`.

---

## Часть 1. Базовый уровень

### Задание 1. Балансировщик

Созданы:
- Security Group `lab6-alb-sg`: входящий HTTP (80) из `0.0.0.0/0`;
- Security Group `lab6-web-sg` для серверов: HTTP (80) только от `lab6-alb-sg`, SSH (22) только от `timecapsule-dev-bastion-sg`;
- целевая группа `lab6-tg`: тип Instances, HTTP:80, VPC `timecapsule-dev-vpc`, проверка работоспособности `GET /health` каждые 10 секунд;
- балансировщик `lab6-alb`: Application Load Balancer, Internet-facing, подсети `timecapsule-dev-public-a` и `timecapsule-dev-public-b`, listener HTTP:80 → `lab6-tg`.

![Целевая группа](images/01-target-group.png)  
*Целевая группа `lab6-tg` с проверкой `/health` каждые 10 секунд.*

![Балансировщик](images/01-alb.png)  
*Балансировщик `lab6-alb` в двух публичных подсетях, listener HTTP:80 → `lab6-tg`.*

![503](images/01-alb-503.png)  
*Ответ балансировщика до запуска серверов: `503 Service Temporarily Unavailable`.*

**Какой ответ вернул балансировщик и почему? Зачем ему подсети в двух зонах?**  
Балансировщик вернул `503 Service Temporarily Unavailable`: он работает и принимает запрос, но в целевой группе `lab6-tg` ещё нет ни одного исправного сервера, и передать запрос некуда. Application Load Balancer требует подсети минимум в двух зонах доступности: в каждой из них AWS запускает свой узел балансировщика. Если одна зона откажет, узел в другой продолжит принимать запросы и передавать их серверам, оставшимся в живых.

### Задание 2. Группа Auto Scaling

Создан шаблон запуска `lab6-lt`: Amazon Linux 2023, `t3.micro`, ключ `eugeniu-keypair`, Security Group `lab6-web-sg`, подсеть не указана, в User data — скрипт установки nginx, который выводит имя сервера и его зону и создаёт файл `/health`.

Создана группа `lab6-asg`: шаблон `lab6-lt`, подсети `timecapsule-dev-public-a` и `timecapsule-dev-public-b`, подключение к `lab6-tg`, включены проверки ELB, размер: desired 2, min 2, max 4. Политика target tracking держит метрику **Application Load Balancer request count per target** около **50**.

![Цели healthy](images/02-targets-healthy.png)  
*Обе цели в `lab6-tg` в состоянии healthy, в разных зонах.*

![Первый сервер](images/02-server-a.png)  
*Ответ первого сервера: имя и зона eu-north-1a.*

![Второй сервер](images/02-server-b.png)  
*После обновления страницы отвечает второй сервер в зоне eu-north-1b.*

![Политика масштабирования](images/02-scaling-policy.png)  
*Политика target tracking: RequestCountPerTarget = 50.*

**Чем группа Auto Scaling отличается от целевой группы? Почему в шаблоне нет подсети?**  
Целевая группа — это список серверов, которым балансировщик передаёт запросы; она проверяет их здоровье и решает, куда направить трафик, но сама серверы не создаёт и не удаляет. Группа Auto Scaling управляет количеством серверов: запускает их из шаблона, заменяет неисправные, добавляет и убирает по нагрузке, а новые серверы сама регистрирует в целевой группе. Подсеть в шаблоне не указана, потому что её выбирает группа: она распределяет серверы поровну между зонами из своего списка подсетей, а шаблон с жёстко заданной подсетью запускал бы все серверы в одной зоне.

### Задание 3. Нагрузка

Нагрузка запускалась с bastion скриптом, который 10 минут подряд отправляет запросы балансировщику:

```bash
ALB=<DNS-имя lab6-alb>
end=$((SECONDS+600)); while [ $SECONDS -lt $end ]; do curl -s -o /dev/null http://$ALB/; done
```

![Метрика](images/03-metric.png)  
*График RequestCountPerTarget: рост во время нагрузки и падение после запуска новых серверов.*

![История тревоги](images/03-alarm-history.png)  
*История тревог: AlarmHigh перешла в состояние ALARM во время нагрузки, AlarmLow — после её окончания.*

![Activity: рост](images/03-activity-scale-out.png)  
*Вкладка Activity: группа запускает новые серверы, в поле Cause указана тревога AlarmHigh.*

![Activity: уменьшение](images/03-activity-scale-in.png)  
*Вкладка Activity: после окончания нагрузки группа завершает лишние серверы и возвращается к двум.*

**Сколько серверов запустила группа и почему не больше четырёх? Почему метрика упала после запуска новых серверов? Почему группа добавляет серверы быстрее, чем убирает?**  
Группа добавила серверы сверх двух исходных и дошла до <!-- число серверов по вкладке Activity --> серверов. Больше четырёх она запустить не может: это максимальный размер группы, который защищает от неограниченного роста расходов. Метрика RequestCountPerTarget — это число запросов, делённое на число исправных серверов: общий поток запросов не уменьшился, но делится теперь на большее число серверов, поэтому на каждый приходится меньше. Target tracking добавляет серверы быстро (тревога AlarmHigh срабатывает уже через несколько минут превышения), чтобы пользователи не страдали от перегрузки, а убирает осторожно (AlarmLow ждёт около 15 минут низкой нагрузки): иначе при колебаниях трафика группа постоянно запускала бы и удаляла серверы.

### Завершение Части 1

Удалены группа `lab6-asg` (вместе с её серверами), балансировщик `lab6-alb`, целевая группа `lab6-tg`, шаблон `lab6-lt` и группы безопасности `lab6-alb-sg`, `lab6-web-sg`.

---

## Часть 2. Продвинутый уровень

### Задание 4. Сессии в DynamoDB

Создана таблица **`timecapsule-dev-sessions`**: ключ раздела `id` (String), режим On-demand, TTL по атрибуту `expires`.

Создана политика **`timecapsule-dev-app-sessions`**, которая разрешает для этой таблицы только `GetItem`, `PutItem`, `UpdateItem` и `DeleteItem`, и прикреплена к роли `timecapsule-dev-app-role`:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "AppSessions",
      "Effect": "Allow",
      "Action": [
        "dynamodb:GetItem",
        "dynamodb:PutItem",
        "dynamodb:UpdateItem",
        "dynamodb:DeleteItem"
      ],
      "Resource": "arn:aws:dynamodb:eu-north-1:<account-id>:table/timecapsule-dev-sessions"
    }
  ]
}
```

В приложении (`open_capsules_php_functional`) в `src/bootstrap.php` вместо `session_save_path()` до `session_start()` зарегистрирован обработчик сессий AWS SDK:

```php
use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDb\SessionHandler;

$handler = SessionHandler::fromClient(
    new DynamoDbClient(['region' => config('AWS_REGION', 'eu-north-1')]),
    ['table_name' => config('SESSIONS_TABLE', 'timecapsule-dev-sessions')]
);
$handler->register();
```

В `.env` добавлено `SESSIONS_TABLE=timecapsule-dev-sessions`. Ключей доступа нет: SDK берёт временные учётные данные роли сервера. Новая версия выпущена на app-server тем же способом, что в ЛР2–ЛР5 (`git pull`, `composer install`, `reload php-fpm`).

![Таблица](images/04-table.png)  
*Таблица `timecapsule-dev-sessions`: ключ `id`, On-demand, TTL по атрибуту `expires`.*

![Сессия в таблице](images/04-session-item.png)  
*Explore table items: сессия после входа в приложение (значение cookie не показано).*

**Почему сессии нельзя оставить в файлах, когда серверов несколько? Зачем Node.js нужен `initialized: true`?**  
Файл сессии создаётся на диске того сервера, который обработал вход. Балансировщик отправляет следующий запрос на любой исправный сервер, и если он попадёт на другой, у того сервера такого файла нет — пользователь окажется не залогинен. Кроме того, при удалении сервера группой Auto Scaling все его сессии пропадают. В DynamoDB сессии общие для всех серверов. `initialized: true` сообщает библиотеке `connect-dynamodb`, что таблица уже создана: без этого параметра она при старте пытается проверить или создать таблицу (`DescribeTable`/`CreateTable`), а у роли приложения таких прав нет, и запуск завершается ошибкой доступа.

### Задание 5. Приложение в группе Auto Scaling

- Создан образ **`timecapsule-dev-app-lab6`** из app-server после выпуска версии с сессиями в DynamoDB: в нём код, `vendor/`, `.env` и настроенные nginx и PHP-FPM.
- Создана Security Group **`timecapsule-dev-alb-sg`**: HTTP (80) из `0.0.0.0/0`. В `timecapsule-dev-web-sg` правило HTTP из `0.0.0.0/0` заменено на HTTP только от `timecapsule-dev-alb-sg`; SSH по-прежнему только от bastion. Доступ к базе сохраняется, потому что `timecapsule-dev-rds-sg` пускает именно эту группу.
- Создан шаблон **`timecapsule-dev-app-lt`**: образ `timecapsule-dev-app-lab6`, `t3.micro`, роль `timecapsule-dev-app-role`, Security Group `timecapsule-dev-web-sg`.
- Созданы целевая группа **`timecapsule-dev-tg`** (HTTP:80, проверка `/health` приложения) и балансировщик **`timecapsule-dev-alb`** (Internet-facing, public-a и public-b, listener HTTP:80).
- Создана группа **`timecapsule-dev-asg`**: public-a и public-b, проверки ELB, размер 2–4, политика target tracking RequestCountPerTarget = 50.
- app-server остановлен, Elastic IP `timecapsule-dev-app-eip` отвязан и освобождён.

![Цели приложения](images/05-targets-healthy.png)  
*Цели `timecapsule-dev-tg` healthy в двух зонах.*

![Сервер 1](images/05-served-by-1.png)  
*Приложение по DNS-имени балансировщика, в подвале Served by — первый сервер.*

![Сервер 2](images/05-served-by-2.png)  
*После обновления страницы Served by — другой сервер, пользователь остаётся в системе.*

**Почему Elastic IP больше не нужен? Почему у всех серверов группы одинаковые .env и секреты? Что станет с проверкой /health, если базу остановить?**  
Пользователи теперь обращаются к постоянному DNS-имени балансировщика, а не к адресу конкретного сервера; серверы группы появляются и исчезают, и закреплять за ними постоянный адрес бессмысленно, а неиспользуемый Elastic IP оплачивается. Все серверы запускаются из одного образа и выполняют одну и ту же роль: подключаются к одной базе `db.timecapsule.internal`, одному бакету и одной таблице сессий, поэтому и настройки у них одинаковые; сервер приложения больше не хранит ничего своего. Если базу остановить, `/health` на всех серверах ответит ошибкой: балансировщик пометит все цели unhealthy и будет возвращать 503, а группа Auto Scaling с проверками ELB начнёт заменять «неисправные» серверы новыми, хотя причина не в них, — до тех пор, пока база снова не заработает.

### Задание 6. Нагрузка на приложение

Нагрузка запускалась тем же скриптом из задания 3 с DNS-именем `timecapsule-dev-alb`, в это время в браузере открывались капсулы и создавалась новая.

![Activity приложения](images/06-activity.png)  
*Вкладка Activity группы `timecapsule-dev-asg`: добавление и удаление серверов во время нагрузки.*

![Метрика приложения](images/06-metric.png)  
*RequestCountPerTarget и тревоги во время нагрузки на приложение.*

**Пришлось ли входить заново, когда группа добавляла или удаляла серверы? Почему?**  
Нет. Сессия хранится не на сервере, а в таблице DynamoDB, общей для всех серверов: cookie браузера содержит только идентификатор сессии, и любой сервер, получивший запрос, читает её из таблицы. Поэтому ни переход запроса на другой сервер, ни удаление сервера группой не приводят к потере входа.

---

## Задание 7. Архитектура и решение

![Схема](images/07-architecture.png)  
*Архитектура после ЛР6: Application Load Balancer в двух публичных подсетях, группа Auto Scaling из 2–4 серверов приложения, сессии в DynamoDB, база в RDS, вложения в S3.*

ADR: [docs/adr/0005-session-storage.md](../docs/adr/0005-session-storage.md)

---

## Ответы на контрольные вопросы

**1. Как проходит запрос от браузера до базы и таблицы сессий?**  
Браузер разрешает DNS-имя балансировщика и отправляет HTTP-запрос его узлу в одной из публичных подсетей; Security Group `timecapsule-dev-alb-sg` пропускает порт 80 из интернета. Балансировщик выбирает исправный сервер из `timecapsule-dev-tg` и передаёт ему запрос; `timecapsule-dev-web-sg` пропускает HTTP только от балансировщика. PHP читает идентификатор сессии из cookie и по нему получает сессию из DynamoDB по HTTPS (`GetItem`), подписывая запрос временными учётными данными роли `timecapsule-dev-app-role`. Данные капсул приложение берёт из RDS по имени `db.timecapsule.internal` (CNAME на endpoint) через порт 5432, который `timecapsule-dev-rds-sg` открывает только для `timecapsule-dev-web-sg`, а вложения отдаёт подписанными ссылками S3.

**2. Чем проверка балансировщика отличается от проверки группы Auto Scaling?**  
Проверка балансировщика (`GET /health` каждые 10 секунд) решает, отправлять ли на сервер трафик: неисправный сервер просто перестаёт получать запросы, но продолжает работать. Проверка группы Auto Scaling решает, нужно ли заменить сервер: по умолчанию она смотрит только на статус EC2 (жива ли виртуальная машина), а с включёнными проверками ELB учитывает и мнение балансировщика — сервер, не прошедший `/health`, группа завершает и запускает вместо него новый.

**3. Что произойдёт при отказе зоны eu-north-1a?**  
Узел балансировщика и серверы группы в eu-north-1a станут недоступны; балансировщик продолжит работать через узел в eu-north-1b и отправит все запросы оставшимся серверам, а группа Auto Scaling запустит недостающие серверы в eu-north-1b, чтобы вернуться к желаемому количеству. Сессии в DynamoDB и файлы в S3 региональные и от отказа зоны не пострадают, пользователи не потеряют вход. База `timecapsule-dev-rds` работает в eu-north-1b, поэтому отказ eu-north-1a её не затронет; а вот отказ eu-north-1b остановил бы базу и всё приложение — для защиты от этого нужен RDS Multi-AZ.

---

## Завершение работы

Балансировщик `timecapsule-dev-alb` и группа `timecapsule-dev-asg` удалены после занятия. Таблица `timecapsule-dev-sessions`, целевая группа, политика, образ и шаблон оставлены для следующих работ. База, bastion и остальные виртуальные машины остановлены.

---

## Использованные источники

- Лекция «Масштабирование и балансировка нагрузки»
- [Elastic Load Balancing: Application Load Balancers](https://docs.aws.amazon.com/elasticloadbalancing/latest/application/introduction.html)
- [Amazon EC2 Auto Scaling: target tracking scaling policies](https://docs.aws.amazon.com/autoscaling/ec2/userguide/as-scaling-target-tracking.html)
- [AWS SDK for PHP: DynamoDB Session Handler](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/service_dynamodb-session-handler.html)
