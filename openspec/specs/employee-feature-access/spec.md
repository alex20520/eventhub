# employee-feature-access Specification

## Purpose

Предоставлять сотрудникам предварительную числовую сводку занятости мероприятия при включённом серверном флаге, сохраняя проверку базовых прав и независимость обязательных рабочих функций.

## Requirements

### Requirement: Server-side feature eligibility

API SHALL выдавать сводку только при одновременном выполнении трёх условий: серверный флаг включён, текущему пользователю назначена ROLE_EMPLOYEE и у него есть базовое рабочее право на мероприятие. Базовое право SHALL означать ROLE_ADMIN либо ROLE_ORGANIZER с актуальным назначением.

#### Scenario: Employee flag enabled

- **WHEN** флаг включён и назначенный организатор с ROLE_EMPLOYEE запрашивает сводку своего события
- **THEN** API возвращает сводку
- **AND** тот же организатор без ROLE_EMPLOYEE получает HTTP 403

#### Scenario: Employee without event access

- **WHEN** сотрудник без роли администратора и назначения организатора запрашивает сводку чужого события
- **THEN** API возвращает HTTP 403 без сводки

#### Scenario: Employee administrator

- **WHEN** администратор с ROLE_EMPLOYEE запрашивает сводку существующего мероприятия при включённом флаге
- **THEN** отдельное назначение организатора не требуется
- **AND** администратор без ROLE_EMPLOYEE не получает предварительную функцию

### Requirement: Trusted employee membership and eligibility hints

Принадлежность к сотрудникам SHALL определяться из актуальных серверных ролей, а не email-доменом, cookie, query или заголовком клиента. Основные рабочие ответы SHALL содержать серверный признак доступности сводки для навигации; этот признак SHALL NOT заменять проверку самого метода.

#### Scenario: Spoof employee status

- **WHEN** обычный пользователь передаёт роль или признак сотрудника в запросе
- **THEN** это не меняет серверные полномочия и не открывает сводку

#### Scenario: Employee role revoked after navigation

- **GIVEN** рабочая страница ранее получила признак доступной сводки
- **WHEN** ROLE_EMPLOYEE отозвана и пользователь вызывает метод прежним токеном
- **THEN** API возвращает HTTP 403 без повторного входа

#### Scenario: Eligibility hint is false

- **WHEN** пользователю доступен обычный рабочий список, но хотя бы одно условие функции не выполнено
- **THEN** список возвращает признак недоступности предварительной сводки без скрытия обязательных данных

### Requirement: Consistent numeric occupancy summary

Сводка SHALL возвращать eventId, capacity, confirmedSeats, heldSeats, occupiedSeats, availableSeats, capacityConflict и calculatedAt на одном снимке и серверном моменте. Занятость SHALL использовать подтверждённые места и только действующие резервы по правилу ядра; персональные данные SHALL NOT включаться.

#### Scenario: Reservation expires without a worker

- **WHEN** holdExpiresAt <= calculatedAt при остановленном worker
- **THEN** резерв не входит в heldSeats и occupiedSeats
- **AND** confirmedSeats + heldSeats = occupiedSeats

#### Scenario: Capacity conflict

- **WHEN** ядро сообщает конфликт вместимости или занятость превышает capacity
- **THEN** capacityConflict=true и availableSeats=0
- **AND** фактическая occupiedSeats не обрезается до вместимости

#### Scenario: Concurrent capacity or registration update

- **WHEN** импорт или создание места совпадает с чтением сводки
- **THEN** счётчики и capacity относятся к одному снимку
- **AND** ответ не содержит имён, email, платёжных ссылок или данных отдельных мест

### Requirement: Server-owned default-off flag

Флаг SHALL по умолчанию быть выключен и управляться серверной конфигурацией с документированными ответственным и способом включения/выключения. Клиентский переключатель SHALL NOT открывать API. После применения выключенной конфигурации следующий запрос SHALL не получать сводку.

#### Scenario: Flag disabled

- **WHEN** авторизованный пользователь запрашивает сводку при выключенном флаге
- **THEN** API возвращает HTTP 404 feature_not_available без данных сводки
- **AND** отсутствие сессии по-прежнему обрабатывается как HTTP 401

#### Scenario: Disable after demonstration

- **GIVEN** функция была включена и допущенный сотрудник получил сводку
- **WHEN** выключенная конфигурация применена к API
- **THEN** прежняя ссылка и клиентское состояние не сохраняют доступ

### Requirement: Preview isolation from mandatory management

Выключение или отказ доступа к сводке SHALL NOT отключать разрешённые рабочие списки, CSV, административную историю и обязательное предупреждение о конфликте вместимости. Сводка SHALL иметь самостоятельную серверную проверку и не попадать в общий публичный кэш.

#### Scenario: Ordinary organizer keeps required operations

- **WHEN** организатор без роли сотрудника работает с назначенным мероприятием
- **THEN** список, CSV и предупреждение доступны по обычным правам при любом состоянии флага
- **AND** сводка остаётся недоступной

#### Scenario: Direct API access bypasses hidden navigation

- **WHEN** пользователь вручную вызывает метод без разрешения, несмотря на скрытую кнопку
- **THEN** backend отклоняет запрос и не выдаёт данные
- **AND** защита не зависит от наличия Next.js

#### Scenario: Private response headers

- **WHEN** допущенный сотрудник получает сводку
- **THEN** ответ имеет Cache-Control: no-store и описан в общем backend OpenAPI
- **AND** другой пользователь не получает его через общий кэш
