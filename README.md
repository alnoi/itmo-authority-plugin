# ITMO Authority Plugin

Proof of concept для вики-конспектов на MediaWiki с авторизацией через MyITMO-подобный OAuth/OIDC flow и ролевой моделью для учебных секций.

Проект поднимает локальную MediaWiki, MariaDB и отдельный mock-сервис MyITMO. Mock нужен, чтобы можно было вручную проверить вход, назначение ролей, предложения правок и approve-flow без доступа к настоящему MyITMO.

## Что здесь реализовано

- Вход в MediaWiki через страницу `Special:UniversityLogin`.
- Локальный mock MyITMO на `http://localhost:8081`.
- Автоматическое создание wiki-пользователя после входа.
- Стартовая роль для обычных пользователей: `student`.
- Встроенный общий администратор: `ItmoAdmin`.
- Управление ролями через `Special:UniversityRoles`.
- Предложения правок через `Special:UniversitySuggestions`.
- Проверка прав по секциям: учитель и редактор могут работать только в назначенных секциях.
- Обратная совместимость со стандартным входом MediaWiki 1.30: `Special:UserLogin` и `Special:CreateAccount` могут работать рядом с ItmoID.
- Dev seed базы данных, чтобы после clone можно было поднять уже готовое demo-состояние.

## Архитектура

Сервисы в `docker-compose.yml`:

- `mediawiki` - MediaWiki 1.30 с расширением `SecureUniversityAuth`, доступна на `http://localhost:8080`.
- `mariadb` - MariaDB 10.4, хранит страницы, пользователей, историю правок и группы MediaWiki.
- `mock-myitmo` - локальная заглушка MyITMO/OIDC, доступна на `http://localhost:8081`.

Основные файлы:

- `extensions/SecureUniversityAuth` - расширение MediaWiki.
- `mock-myitmo/index.php` - mock OAuth/OIDC provider.
- `mediawiki/LocalSettings.php` - настройки MediaWiki и прав.
- `db/init/001-mediawiki.sql` - SQL dump demo-базы.
- `data/secureauth/roles.json` - назначения секций для учителей и редакторов.
- `data/secureauth/identities.json` - привязки ItmoID-профилей к wiki-пользователям.
- `data/secureauth/suggestions.json` - предложения правок и их статусы.

## Быстрый старт

```bash
docker compose up -d --build
```

Открыть wiki:

```text
http://localhost:8080
```

Открыть mock MyITMO:

```text
http://localhost:8081
```

Если база создается впервые, MariaDB автоматически импортирует:

```text
db/init/001-mediawiki.sql
```

Важно: SQL-файлы из `docker-entrypoint-initdb.d` выполняются только при первом создании пустого volume `mariadb_data`. Если у тебя уже был старый volume, seed сам повторно не применится.

Полный сброс локального состояния:

```bash
docker compose down -v
docker compose up -d --build
```

Команда `down -v` удаляет локальную базу и volume с картинками, поэтому используй ее только для dev reset.

## Режим совместимости с NEERC MediaWiki

На `neerc.ifmo.ru/wiki` используется стандартная MediaWiki 1.30.0: в списке спецстраниц доступны обычные `Служебная:Вход` и `Служебная:Создать учётную запись`, а вход идет через стандартную форму MediaWiki.

По умолчанию проект оставляет этот legacy-вход включенным:

```env
SECURE_UNIVERSITY_AUTH_LEGACY_MEDIAWIKI_LOGIN=1
```

В этом режиме `Special:UserLogin` и `Special:CreateAccount` не перехватываются расширением, а ItmoID доступен отдельной ссылкой `Special:UniversityLogin` и пунктом персонального меню. Если нужен строгий ItmoID-only режим, поставь:

```env
SECURE_UNIVERSITY_AUTH_LEGACY_MEDIAWIKI_LOGIN=0
```

## Demo-пользователи MyITMO

На странице входа mock MyITMO покажет кнопки пользователей:

| Mock user | Wiki login | Роль после входа |
| --- | --- | --- |
| `admin` | `ItmoAdmin` | общий администратор |
| `andrey` | `AndreyTeacherCandidate` | ученик из MyITMO, в seed уже назначен учителем `DiscreteMath` |
| `ivan` | `IvanStudent` | ученик из MyITMO, в seed уже назначен редактором `DiscreteMath` |
| `petr` | `PetrStudent` | ученик |

Mock MyITMO возвращает профиль через `userinfo` с полями:

- `sub`
- `preferred_username`
- `name`
- `given_name`
- `family_name`
- `email`
- `itmo_role`

Обычные пользователи приходят с `itmo_role = student`. Только `ItmoAdmin` приходит с `itmo_role = globaladmin`, чтобы можно было первично раздать роли внутри wiki.

## Обратная совместимость с существующими пользователями

Если пользователь уже залогинен в MediaWiki старым способом и проходит вход через ItmoID, расширение привязывает пришедшие из ItmoID идентификаторы (`sub` и email) к текущему wiki-пользователю. Эта привязка сохраняется в:

```text
data/secureauth/identities.json
```

После этого повторные входы через ItmoID будут открывать тот же wiki-аккаунт, даже если имя из `preferred_username` отличается от старого локального имени. Это сохраняет историю правок, группы и назначения секций у уже существующих аккаунтов.

Для старых NEERC-аккаунтов, где в таблице `user` часто пустой `user_email`, расширение также пытается найти существующего пользователя по `user_real_name`. Матч применяется только когда реальное имя из ItmoID совпало ровно с одним пользователем в базе, чтобы не привязать профиль к чужому аккаунту при совпадениях.

Проверить resolver можно maintenance-smoke-тестом:

```bash
docker compose exec mediawiki php extensions/SecureUniversityAuth/maintenance/testIdentityResolution.php
```

Тест проверяет, что уникальный `user_real_name` подхватывает существующего пользователя, неоднозначный `user_real_name` не привязывается, а неизвестное реальное имя не даёт ложного совпадения.

## Роли

В PoC есть пять уровней доступа.

| Роль | Что может |
| --- | --- |
| Гость | Читать страницы и отправлять анонимные предложения правок. |
| Ученик | Читать страницы и отправлять предложения правок от своего wiki-имени. |
| Редактор | Редактировать и создавать страницы внутри назначенной секции. |
| Учитель | Редактировать свою секцию, утверждать предложения, назначать редакторов в своей секции. |
| Общий администратор | Управлять всеми ролями и секциями, редактировать все страницы. |

Секция определяется префиксом страницы. Например, для секции `DiscreteMath` валидные страницы:

```text
DiscreteMath/Intro
DiscreteMath/GraphTheory
DiscreteMath/NewTopic
```

Учитель или редактор секции `DiscreteMath` не должен получать прямое редактирование страницы `Algorithms/DFS`.

## Основные страницы

Вход через MyITMO:

```text
http://localhost:8080/index.php/Special:UniversityLogin
```

Управление ролями:

```text
http://localhost:8080/index.php/Special:UniversityRoles
```

Предложенные правки:

```text
http://localhost:8080/index.php/Special:UniversitySuggestions
```

Demo-страницы:

```text
http://localhost:8080/index.php/DiscreteMath/Intro
http://localhost:8080/index.php/DiscreteMath/GraphTheory
```

## Как проверить полный сценарий

1. Открой `Special:UniversityLogin`.
2. Нажми `Войти через MyITMO`.
3. В mock MyITMO выбери `ItmoAdmin`.
4. Открой `Special:UniversityRoles`.
5. Назначь пользователя `AndreyTeacherCandidate` учителем секции `DiscreteMath`, если хочешь повторить настройку с нуля.
6. Выйди и войди как `AndreyTeacherCandidate`.
7. Открой `Special:UniversityRoles`.
8. Назначь `IvanStudent` редактором секции `DiscreteMath`.
9. Выйди и войди как `PetrStudent`.
10. Открой `Special:UniversitySuggestions`.
11. Создай предложение для страницы `DiscreteMath/GraphTheory` или `DiscreteMath/NewTopic`.
12. Войди обратно как `AndreyTeacherCandidate`.
13. Открой `Special:UniversitySuggestions`.
14. Нажми `Утвердить` или `Отклонить`.

Если предложение утверждено, текст попадет в целевую страницу. Если страницы еще не было, она будет создана.

## Как учителю создать новую страницу

Учитель секции может создать страницу двумя способами.

Через ссылку на существующей странице:

```wiki
* [[DiscreteMath/NewTopic|Новая тема]]
```

После сохранения ссылка будет красной, если страницы еще нет. Нажми ее, впиши текст и сохрани.

Через прямой URL:

```text
http://localhost:8080/index.php?title=DiscreteMath/NewTopic&action=edit
```

Главное правило: название страницы должно начинаться с назначенного префикса секции.

## Как работает seed базы

В репозитории есть SQL dump:

```text
db/init/001-mediawiki.sql
```

Он подключен в `docker-compose.yml`:

```yaml
mariadb:
  volumes:
    - mariadb_data:/var/lib/mysql
    - ./db/init:/docker-entrypoint-initdb.d:ro
```

При первом запуске MariaDB видит пустой `/var/lib/mysql`, создает базу `mediawiki` и применяет SQL из `db/init`.

Если volume уже существует, init-файлы не применяются. Для повторного применения seed есть два варианта.

Полный reset:

```bash
docker compose down -v
docker compose up -d --build
```

Ручной импорт поверх текущей базы:

```bash
docker compose exec -T mariadb mariadb -u root -proot_password < db/init/001-mediawiki.sql
```

Dump содержит `DROP TABLE IF EXISTS`, поэтому ручной импорт заменит текущие таблицы MediaWiki.

## Как обновить dump после изменений

Если ты поменял demo-страницы, пользователей или группы и хочешь сохранить это состояние для других:

```bash
docker compose exec -T mariadb mariadb-dump \
  -u root -proot_password \
  --single-transaction \
  --skip-lock-tables \
  --databases mediawiki \
  > db/init/001-mediawiki.sql
```

После этого проверь, что JSON-состояние тоже актуально:

```text
data/secureauth/roles.json
data/secureauth/suggestions.json
```

MariaDB хранит wiki-страницы, пользователей, историю и MediaWiki-группы. JSON-файлы хранят привязку ItmoID к wiki-пользователям, привязку ролей к предметным секциям и очередь предложений правок.

## Mock MyITMO API

Mock реализует OIDC-похожие endpoints:

```text
/.well-known/openid-configuration
/auth/realms/itmo/.well-known/openid-configuration
/auth/realms/itmo/protocol/openid-connect/auth
/auth/realms/itmo/protocol/openid-connect/token
/auth/realms/itmo/protocol/openid-connect/userinfo
/auth/realms/itmo/protocol/openid-connect/certs
```

Это не production OAuth provider. Token здесь является base64url JSON payload без реальной подписи. Для PoC этого достаточно, чтобы проверить поведение MediaWiki-расширения.

## Troubleshooting

Если `localhost:8080` не открывается, проверь контейнеры:

```bash
docker compose ps
```

Если wiki пустая или просит установку, скорее всего, был создан новый контейнер без seed или используется старый/битый volume. Для dev reset:

```bash
docker compose down -v
docker compose up -d --build
```

Если роли или предложения не сохраняются, проверь права на локальную папку:

```bash
chmod -R a+rw data/secureauth
```

Если порт занят, поменяй проброс в `docker-compose.yml`:

```yaml
ports:
  - "8082:80"
```

## Production note

Это dev/PoC окружение. Здесь намеренно простые пароли, локальный mock OAuth provider и seed-дамп. Для production нужно заменить mock на настоящий MyITMO/OIDC provider, вынести секреты в env/secret storage и пересмотреть хранение ролей/секций.
