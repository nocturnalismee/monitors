-- P1-8: redact public alert messages by default.
-- Existing installs that kept the old default ('0') are switched to the
-- redacting default; admins can opt out again from Settings → Public Alert Message.
UPDATE app_settings
SET setting_value = '1'
WHERE setting_key = 'public_alerts_redact_message'
  AND setting_value = '0';