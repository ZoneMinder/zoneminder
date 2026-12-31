--
-- This updates a 1.39.65 database to 1.39.66
--

--
-- Add Auth_Failures: failed logins per client address and per name+address,
-- for the login throttle. KeyHash is an HMAC of the address, or of the typed
-- name and the address, under ZM_AUTH_HASH_SECRET.
--

SELECT 'Checking for Auth_Failures table';
CREATE TABLE IF NOT EXISTS `Auth_Failures` (
  `Scope` enum('addr','name_addr') NOT NULL,
  `KeyHash` binary(32) NOT NULL,
  `Failures` int(10) unsigned NOT NULL default 0,
  `LastAt` datetime NOT NULL,
  `BlockedUntil` datetime default NULL,
  PRIMARY KEY (`Scope`, `KeyHash`),
  KEY `Auth_Failures_LastAt_idx` (`LastAt`)
) ENGINE=InnoDB;
