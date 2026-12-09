-- Migration : ajout des colonnes email et password à la table users.
-- À jouer sur une base existante créée avec une version antérieure de lego.sql.
-- Rejouable (colonne/contrainte ajoutées seulement si absentes).

BEGIN;

ALTER TABLE users ADD COLUMN IF NOT EXISTS email    text;
ALTER TABLE users ADD COLUMN IF NOT EXISTS password text;

-- Valeurs provisoires pour les comptes existants.
-- Le mot de passe est "changeme" (hash bcrypt) : à changer.
UPDATE users SET email = 'hugues@example.com' WHERE username = 'Hugues' AND email IS NULL;
UPDATE users SET email = 'user' || id || '@example.com' WHERE email IS NULL;
UPDATE users SET password = '$2y$12$20YPiWOGtvnFuprG6EKZO.1kEs/DR8HilYtVUI.KSSMHAmLva96Ju'
WHERE password IS NULL;

ALTER TABLE users ALTER COLUMN email    SET NOT NULL;
ALTER TABLE users ALTER COLUMN password SET NOT NULL;

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'users_email_key') THEN
    ALTER TABLE users ADD CONSTRAINT users_email_key UNIQUE (email);
  END IF;
END
$$;

COMMIT;
