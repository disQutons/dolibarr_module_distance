
CREATE TABLE IF NOT EXISTS `llx_distance` (
    `rowid` INT AUTO_INCREMENT PRIMARY KEY,
    `fk_soc` INT NOT NULL,
    `nb_kms` DECIMAL(10,2) NULL,
    `nb_time` INT COMMENT 'Durée en secondes',
    `date_calcul` DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`fk_soc`) REFERENCES `llx_societe`(`rowid`) ON DELETE CASCADE
) ENGINE=InnoDB;
