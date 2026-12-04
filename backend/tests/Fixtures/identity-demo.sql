INSERT INTO identity_user (id, normalized_email, roles, organizer_source_id)
VALUES (gen_random_uuid(), 'organizer@example.test', '["ROLE_ORGANIZER"]', '2'),
       (gen_random_uuid(), 'second-organizer@example.test', '["ROLE_ORGANIZER"]', '3'),
       (gen_random_uuid(), 'admin@example.test', '["ROLE_ADMIN"]', NULL)
ON CONFLICT (normalized_email) DO UPDATE SET roles = EXCLUDED.roles, organizer_source_id = EXCLUDED.organizer_source_id;
