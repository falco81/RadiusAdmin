-- Drop an update repository saved before the project had its public one,
-- so that the built-in default (falco81/RadiusAdmin) applies.
DELETE FROM rd_settings WHERE name = 'update_repo' AND (value = '' OR value LIKE '%radiusdeck%');
