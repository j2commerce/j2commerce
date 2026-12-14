ALTER TABLE `#__j2commerce_geocode_cache` ADD COLUMN `precision` varchar(20) NOT NULL DEFAULT '' AFTER `longitude` /** CAN FAIL **/;
ALTER TABLE `#__j2commerce_geocode_cache` ADD COLUMN `source` varchar(50) NOT NULL DEFAULT '' AFTER `precision` /** CAN FAIL **/;
CREATE TABLE IF NOT EXISTS `#__j2commerce_geocode_throttle` (
  `service` varchar(50) NOT NULL,
  `next_slot` bigint NOT NULL DEFAULT 0 COMMENT 'Next free request time, Unix time in microseconds',
 PRIMARY KEY (`service`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
