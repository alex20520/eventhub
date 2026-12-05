INSERT INTO identity_user (id, normalized_email, roles, organizer_source_id)
VALUES (gen_random_uuid(), 'organizer@example.test', '["ROLE_ORGANIZER"]', '2'),
       (gen_random_uuid(), 'second-organizer@example.test', '["ROLE_ORGANIZER"]', '3'),
       (gen_random_uuid(), 'admin@example.test', '["ROLE_ADMIN"]', NULL),
       (gen_random_uuid(), 'employee-organizer@example.test', '["ROLE_ORGANIZER","ROLE_EMPLOYEE"]', '4'),
       (gen_random_uuid(), 'unassigned-employee-organizer@example.test', '["ROLE_ORGANIZER","ROLE_EMPLOYEE"]', '5'),
       (gen_random_uuid(), 'employee-admin@example.test', '["ROLE_ADMIN","ROLE_EMPLOYEE"]', NULL),
       (gen_random_uuid(), 'employee@example.test', '["ROLE_EMPLOYEE"]', NULL)
ON CONFLICT (normalized_email) DO UPDATE SET roles = EXCLUDED.roles, organizer_source_id = EXCLUDED.organizer_source_id;
