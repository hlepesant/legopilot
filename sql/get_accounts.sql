SELECT
    acme_accounts.id            AS account_id,
    acme_accounts.email,
    acme_accounts.accepttos,
    acme_accounts.status        AS account_status,
    acme_accounts.created_at    AS account_created_at,
    organizations.id            AS organization_id,
    organizations.name          AS organization_name,
    acme_key_types.type         AS key_type,
    acme_servers.shortcode      AS server_shortcode,
    acme_servers.status         AS server_status
FROM acme_accounts
INNER JOIN organizations
    ON acme_accounts.organization_id = organizations.id
INNER JOIN acme_key_types
    ON acme_accounts.key_type_id = acme_key_types.id
INNER JOIN acme_servers
    ON acme_accounts.server_id = acme_servers.id;
