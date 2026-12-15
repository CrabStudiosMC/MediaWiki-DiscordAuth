CREATE TABLE /*_*/discordlogin_link (
  dl_user INTEGER NOT NULL PRIMARY KEY,
  dl_discord VARCHAR(20) NOT NULL UNIQUE,
  dl_verified SMALLINT NOT NULL DEFAULT 0,
  dl_verified_at BIGINT NOT NULL DEFAULT 0
);
