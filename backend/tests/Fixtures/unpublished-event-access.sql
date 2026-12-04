BEGIN;

INSERT INTO event_content (source_id, title, description, summary, starts_at, timezone, capacity, published)
VALUES ('acceptance-unpublished-43', '4.3: снятое мероприятие', 'Закрытые детали для участника и коллеги',
        'Сценарий допуска по действующему личному месту', '2030-01-20T12:00:00+03:00', 'Europe/Moscow', 20, false)
ON CONFLICT (source_id) DO UPDATE SET published = false;

INSERT INTO identity_user (id, normalized_email, roles) VALUES
('43e00000-0000-4000-8000-000000000001', 'unpublished-attendee@example.test', '["ROLE_PARTICIPANT"]'),
('43e00000-0000-4000-8000-000000000002', 'unpublished-colleague@example.test', '["ROLE_PARTICIPANT"]'),
('43e00000-0000-4000-8000-000000000003', 'unpublished-representative@example.test', '["ROLE_PARTICIPANT"]'),
('43e00000-0000-4000-8000-000000000004', 'unpublished-pending@example.test', '["ROLE_PARTICIPANT"]'),
('43e00000-0000-4000-8000-000000000005', 'unpublished-cancelled@example.test', '["ROLE_PARTICIPANT"]'),
('43e00000-0000-4000-8000-000000000006', 'unpublished-expired@example.test', '["ROLE_PARTICIPANT"]'),
('43e00000-0000-4000-8000-000000000007', 'unpublished-outsider@example.test', '["ROLE_ADMIN", "ROLE_ORGANIZER"]')
ON CONFLICT (normalized_email) DO NOTHING;

INSERT INTO registration_group (id, event_id, created_by, registration_mode)
SELECT '43e00000-0000-4000-8000-000000000100', 'acceptance-unpublished-43', id, 'group'
FROM identity_user WHERE normalized_email = 'unpublished-representative@example.test'
ON CONFLICT (id) DO NOTHING;

INSERT INTO registration (id, event_id, group_id, created_by, participant_id, normalized_email,
    participant_email_snapshot, participant_name_snapshot, status, price_amount_minor, price_currency,
    hold_created_at, hold_expires_at, confirmed_at)
SELECT fixtures.id::uuid, 'acceptance-unpublished-43', '43e00000-0000-4000-8000-000000000100', author.id,
    CASE WHEN fixtures.colleague THEN NULL ELSE participant.id END, participant.normalized_email,
    participant.normalized_email, fixtures.name, fixtures.status,
    CASE WHEN fixtures.status = 'pending_payment' THEN 10000 ELSE 0 END,
    CASE WHEN fixtures.status = 'pending_payment' THEN 'RUB' ELSE NULL END,
    CASE WHEN fixtures.status = 'pending_payment' THEN clock_timestamp() - interval '2 hours' ELSE NULL END,
    CASE WHEN fixtures.status = 'pending_payment'
        THEN date_trunc('second', clock_timestamp()) + fixtures.deadline ELSE NULL END,
    CASE WHEN fixtures.status = 'confirmed' THEN clock_timestamp() ELSE NULL END
FROM (VALUES
    ('43e00000-0000-4000-8000-000000000101', 'unpublished-attendee@example.test', 'Участник 4.3', 'confirmed', false, interval '0'),
    ('43e00000-0000-4000-8000-000000000102', 'unpublished-colleague@example.test', 'Коллега без participant_id', 'confirmed', true, interval '0'),
    ('43e00000-0000-4000-8000-000000000104', 'unpublished-pending@example.test', 'Действующий резерв 4.3', 'pending_payment', false, interval '1 hour'),
    ('43e00000-0000-4000-8000-000000000105', 'unpublished-cancelled@example.test', 'Отменённое место 4.3', 'cancelled', false, interval '0'),
    ('43e00000-0000-4000-8000-000000000106', 'unpublished-expired@example.test', 'Истёкший резерв 4.3', 'pending_payment', false, interval '-1 hour')
) AS fixtures(id, email, name, status, colleague, deadline)
JOIN identity_user participant ON participant.normalized_email = fixtures.email
CROSS JOIN identity_user author
WHERE author.normalized_email = 'unpublished-representative@example.test'
ON CONFLICT (id) DO UPDATE SET status = EXCLUDED.status, participant_id = EXCLUDED.participant_id,
    price_amount_minor = EXCLUDED.price_amount_minor, price_currency = EXCLUDED.price_currency,
    hold_created_at = EXCLUDED.hold_created_at, hold_expires_at = EXCLUDED.hold_expires_at,
    confirmed_at = EXCLUDED.confirmed_at;

COMMIT;
