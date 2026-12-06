-- The shop's own mailbox (owner decision 2026-12-06): retail@pkapparel.com instead of order@pkapparel.com as the
-- contact email customers see, which also receives the shop's notices. The emails themselves are sent from the mailbox
-- set in the API's .env (MAIL_USERNAME and MAIL_FROM_ADDRESS). Left alone where staff have chosen another address.
-- The website shows the new address after its next deployment, or at once when staff save Company & delivery.
UPDATE settings SET value = JSON_SET(value, '$.email', 'retail@pkapparel.com')
WHERE name = 'contact' AND JSON_UNQUOTE(JSON_EXTRACT(value, '$.email')) = 'order@pkapparel.com';
