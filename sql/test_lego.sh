#!/usr/bin/env bash
# Tests du schéma sql/lego.sql (exécution, rejeu, contraintes, cascades).
# Prérequis : un conteneur PostgreSQL jetable nommé lego-sqltest
#   docker run -d --rm --name lego-sqltest -e POSTGRES_PASSWORD=test docker.io/library/postgres:17-alpine
# Usage     : sql/test_lego.sh sql/lego.sql
# Nettoyage : docker rm -f lego-sqltest
# Chaque cas négatif doit afficher une ligne ERROR ; "!!! ACCEPTÉ" signale une contrainte manquante.
set -u
F="$1"
p(){ docker exec -i lego-sqltest psql -U postgres -X -q -v ON_ERROR_STOP=1 "$@"; }
neg(){ echo "-- $1"; out=$(p -c "$2" 2>&1); echo "$out" | grep -E '^ERROR' || echo "!!! ACCEPTÉ (attendu: rejet)"; }
echo "== run 1"; p < "$F"; echo "exit=$?"
echo "== run 2 (rejeu)"; p < "$F"; echo "exit=$?"
echo "== comptes"; p -At -c "select 'orgs',count(*) from organizations union all select 'users',count(*) from users union all select 'acme_providers',count(*) from acme_providers union all select 'params',count(*) from acme_provider_parameters union all select 'params secrets',count(*) from acme_provider_parameters where is_secret "
echo "== fixture valide"; p -At <<'EOF'
insert into organization_acme_providers(organization_id,provider_id) select o.id,p.id from organizations o, acme_providers p where o.name='Lepesant' and p.code='route53';
insert into acme_accounts(organization_id,key_type_id,server_id,email,accepttos) select o.id,(select id from acme_key_types order by id limit 1),(select id from acme_servers order by id limit 1),'a@b.c',true from organizations o where o.name='Lepesant';
insert into acme_certificate_requests(organization_id,domain,organization_provider_id,account_id) select o.id,'lepesant.com',op.id,(select id from acme_accounts limit 1) from organizations o join organization_acme_providers op on op.organization_id=o.id where o.name='Lepesant';
insert into organization_acme_provider_parameters(organization_provider_id,provider_parameter_id,is_secret,encrypted_value) select op.id,pp.id,true,'\xdeadbeef' from organization_acme_providers op join acme_provider_parameters pp on pp.provider_id=op.provider_id and pp.is_secret;
insert into organization_acme_provider_parameters(organization_provider_id,provider_parameter_id,is_secret,value) select op.id,pp.id,false,'eu-west-3' from organization_acme_providers op join acme_provider_parameters pp on pp.provider_id=op.provider_id and pp.name='AWS_REGION';
select 'certs', count(*) from acme_certificates union all select 'valeurs secrètes', count(*) from organization_acme_provider_parameters where is_secret union all select 'valeurs en clair', count(*) from organization_acme_provider_parameters where not is_secret;
EOF
# id du paramètre par nom
pid(){ echo "(select id from acme_provider_parameters where name='$1')"; }
OPP="insert into organization_acme_provider_parameters(organization_provider_id,provider_parameter_id,is_secret,value,encrypted_value)"
echo "== tests négatifs"
neg "cert domaine Mist + provider Lepesant" "insert into acme_certificate_requests(organization_id,domain,organization_provider_id,account_id) values (2,'mist.fr',1,1)"
neg "cert provider inexistant" "insert into acme_certificate_requests(organization_id,domain,organization_provider_id,account_id) values (1,'lepesant.com',999,1)"
neg "org en double" "insert into organizations(name) values ('Mist')"
neg "username en double" "insert into users(organization_id,username) values (2,'Hugues')"
neg "role invalide" "insert into users(organization_id,username,role) values (1,'bob','root')"
neg "domaine de certificat en majuscules" "insert into acme_certificate_requests(organization_id,domain,organization_provider_id,account_id) values (1,'Foo.COM',1,1)"
neg "paramètre en double" "insert into acme_provider_parameters(provider_id,name) select id,'AWS_ACCESS_KEY_ID' from acme_providers where code='route53'"
neg "valeur en double pour un paramètre" "$OPP values (1,$(pid AWS_REGION),false,'eu-west-1',null)"
neg "non-secret sans valeur" "$OPP values (1,$(pid AWS_HOSTED_ZONE_ID),false,null,null)"
neg "secret stocké en clair dans value" "delete from organization_acme_provider_parameters where provider_parameter_id=$(pid AWS_SECRET_ACCESS_KEY); $OPP values (1,$(pid AWS_SECRET_ACCESS_KEY),true,'clair',null)"
neg "secret avec value ET encrypted_value" "delete from organization_acme_provider_parameters where provider_parameter_id=$(pid AWS_SECRET_ACCESS_KEY); $OPP values (1,$(pid AWS_SECRET_ACCESS_KEY),true,'clair','\\x00')"
neg "non-secret stocké chiffré" "$OPP values (1,$(pid AWS_HOSTED_ZONE_ID),false,null,'\\x00')"
neg "supprimer un paramètre utilisé" "delete from acme_provider_parameters where name='AWS_REGION'"
echo "-- non-secret valide (AWS_HOSTED_ZONE_ID)"; p -At -c "$OPP values (1,$(pid AWS_HOSTED_ZONE_ID),false,'Z123',null)" -c "select 'ok', count(*) from organization_acme_provider_parameters where value='Z123'"
echo "-- is_secret modifiable si aucun usage"; p -At -c "update acme_provider_parameters set is_secret=true where name='GANDIV5_PERSONAL_ACCESS_TOKEN'" -c "select 'ok', count(*) from acme_provider_parameters where name='GANDIV5_PERSONAL_ACCESS_TOKEN'"
neg "key_type invalide" "insert into acme_certificate_requests(organization_id,domain,organization_provider_id,account_id,key_type) values (1,'lepesant.com',1,1,'dsa')"
neg "status invalide" "insert into acme_certificate_requests(organization_id,domain,organization_provider_id,account_id,status) values (1,'lepesant.com',1,1,'ok')"
neg "expires < issued" "insert into acme_certificates (certificate_request_id, status, issued_at, expires_at) select id, 'valid', now(), now() - interval '1 day' from acme_certificate_requests limit 1"
neg "id explicite (identity ALWAYS)" "insert into organizations(id,name) values (99,'X')"
neg "supprimer provider utilisé" "delete from acme_providers where code='route53'"
neg "supprimer org_provider utilisé par un cert" "delete from organization_acme_providers where id=1"
echo "== cascade suppression org Lepesant"; p -At -c "delete from organizations where name='Lepesant'" -c "select 'users',count(*) from users union all select 'certs',count(*) from acme_certificates union all select 'org_prov',count(*) from organization_acme_providers union all select 'org_params',count(*) from organization_acme_provider_parameters union all select 'orgs',count(*) from organizations"
