-- Liste des certificats avec les informations de l'organisation et du
-- compte ACME associé.
-- Les contenus des certificats (crt_content, issuer_crt_content,
-- key_content, json_content) et les secrets du compte (account_key,
-- account_json) ne sont volontairement pas sélectionnés.

SELECT
--    c.id                AS certificate_id,
    c.status            AS certificate_status,
--    c.storage_path,
--    c.issued_at,
    c.expires_at,
--    c.created_at        AS certificate_created_at,
--    r.id                AS certificate_request_id,
    r.domain,
    r.sans,
    r.key_type,
    r.status            AS request_status,
--    o.id                AS organization_id,
    o.name              AS organization_name,
--    a.id                AS acme_account_id,
    a.email             AS acme_account_email,
--    a.status            AS acme_account_status,
    s.shortcode         AS acme_server,
    p.code              AS dns_provider_code
FROM acme_certificates c
JOIN acme_certificate_requests r     ON r.id = c.certificate_request_id
JOIN organizations o                 ON o.id = r.organization_id
JOIN acme_accounts a                 ON a.id = r.account_id
JOIN acme_servers s                  ON s.id = a.server_id
JOIN organization_acme_providers op  ON op.id = r.organization_provider_id
JOIN acme_providers p                ON p.id = op.provider_id
ORDER BY c.created_at DESC;
