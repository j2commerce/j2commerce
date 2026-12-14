-- Sample data, earlier migrators and the MCP and Square plugins stored discount types the coupon form does not offer.
-- The store reads percent and percent_product as a fixed amount; the other names are calculated as the type they become.
UPDATE `#__j2commerce_coupons` SET `value_type` = 'percentage_cart' WHERE `value_type` IN ('percentage', 'percent', 'percentage_discount');
UPDATE `#__j2commerce_coupons` SET `value_type` = 'percentage_product' WHERE `value_type` = 'percent_product';
UPDATE `#__j2commerce_coupons` SET `value_type` = 'fixed_cart' WHERE `value_type` IN ('fixed', 'fixed_amount', '');
