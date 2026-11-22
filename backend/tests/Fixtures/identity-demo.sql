INSERT INTO identity_user (id, normalized_email, roles)
VALUES (gen_random_uuid(), 'organizer@example.test', '["ROLE_ORGANIZER"]'),
       (gen_random_uuid(), 'admin@example.test', '["ROLE_ADMIN"]')
ON CONFLICT (normalized_email) DO UPDATE SET roles = EXCLUDED.roles;
