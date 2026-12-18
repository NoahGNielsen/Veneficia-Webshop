SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS VeneficiaCategories (
    categoryId BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    categoryName VARCHAR(150) NOT NULL,
    categoryDescription TEXT NULL,
    parentCategoryId BIGINT UNSIGNED NULL,
    PRIMARY KEY (categoryId),
    CONSTRAINT fk_VeneficiaCategories_parent
        FOREIGN KEY (parentCategoryId) REFERENCES VeneficiaCategories (categoryId)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaCustomers (
    VeneficiaCustomerId BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(254) NOT NULL,
    firstName VARCHAR(100) NOT NULL,
    lastName VARCHAR(100) NOT NULL,
    phoneNumber VARCHAR(32) NULL,
    passwordHash VARCHAR(255) NOT NULL,
    newsLetterConsent BOOLEAN NOT NULL DEFAULT FALSE,
    newsLetterConsentAt DATETIME NULL,
    accountCreatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lastLoginAt DATETIME NULL,
    addressLine VARCHAR(255) NULL,
    addressPostalCode VARCHAR(20) NULL,
    addressCity VARCHAR(100) NULL,
    PRIMARY KEY (VeneficiaCustomerId),
    UNIQUE KEY uq_VeneficiaCustomers_email (email),
    KEY ix_VeneficiaCustomers_newsLetterConsent (newsLetterConsent)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaEmployees (
    employeeID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    employeeUsername VARCHAR(100) NOT NULL,
    passwordHash VARCHAR(255) NOT NULL,
    PRIMARY KEY (employeeID),
    UNIQUE KEY uq_VeneficiaEmployees_employeeUsername (employeeUsername)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaSuppliers (
    supplierId BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    companyName VARCHAR(200) NOT NULL,
    contactName VARCHAR(150) NULL,
    email VARCHAR(254) NULL,
    phoneNumber VARCHAR(32) NULL,
    cvrNumber VARCHAR(32) NULL,
    addressLine VARCHAR(255) NULL,
    addressPostalCode VARCHAR(20) NULL,
    addressCity VARCHAR(100) NULL,
    PRIMARY KEY (supplierId)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaAttachments (
    attachmentId BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fileName VARCHAR(255) NOT NULL,
    fileUrl VARCHAR(2048) NOT NULL,
    mimeType VARCHAR(127) NOT NULL,
    fileSize BIGINT UNSIGNED NOT NULL,
    altText VARCHAR(500) NULL,
    uploadedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (attachmentId)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaItems (
    itemId BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    itemName VARCHAR(200) NOT NULL,
    itemDescription TEXT NULL,
    itemOptions JSON NULL,
    itemDefaultVariant BIGINT UNSIGNED NULL,
    -- Soft delete (admin/items.php): when an employee deleted the item, and who. NULL while it is live. A deleted item
    -- is hidden from the shop, basket, checkout and sitemaps, but keeps all its rows, so it can be restored.
    deletedAt DATETIME NULL,
    deletedBy BIGINT UNSIGNED NULL,
    PRIMARY KEY (itemId),
    KEY ix_VeneficiaItems_deletedAt (deletedAt),
    CONSTRAINT fk_VeneficiaItems_deletedBy
        FOREIGN KEY (deletedBy) REFERENCES VeneficiaEmployees (employeeID)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaItemVariants (
    itemVariantId BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    itemId BIGINT UNSIGNED NOT NULL,
    varriantType JSON NOT NULL,
    varriantName VARCHAR(150) NOT NULL,
    varriantPrice DECIMAL(10,2) NOT NULL,
    inventoryCount INT UNSIGNED NOT NULL DEFAULT 0,
    varriantWeight INT UNSIGNED NULL COMMENT 'grams, NULL when not set',
    PRIMARY KEY (itemVariantId),
    CONSTRAINT fk_VeneficiaItemVariants_item
        FOREIGN KEY (itemId) REFERENCES VeneficiaItems (itemId)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE VeneficiaItems
    ADD CONSTRAINT fk_VeneficiaItems_defaultVariant
        FOREIGN KEY (itemDefaultVariant) REFERENCES VeneficiaItemVariants (itemVariantId)
        ON DELETE SET NULL;

-- After VeneficiaItems because of the itemId key. discountType is one of:
--   'product'      discountAmount % off one item (all its variants), itemId says which
--   'freeShipping' free shipping, discountAmount is 0
--   'percent'      discountAmount % off the whole order
--   'amount'       discountAmount kr. off the whole order
CREATE TABLE IF NOT EXISTS VeneficiaDiscountCodes (
    discountCodeID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    codeName VARCHAR(150) NOT NULL,
    code VARCHAR(100) NOT NULL,
    validAt DATETIME NOT NULL,
    validUntil DATETIME NULL,
    discountType VARCHAR(30) NOT NULL,
    discountAmount DECIMAL(10,2) NOT NULL,
    itemId BIGINT UNSIGNED NULL,
    PRIMARY KEY (discountCodeID),
    UNIQUE KEY uq_VeneficiaDiscountCodes_code (code),
    CONSTRAINT fk_VeneficiaDiscountCodes_item
        FOREIGN KEY (itemId) REFERENCES VeneficiaItems (itemId)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaOrdre (
    ordreID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    -- NULL for an order placed as a guest (without an account); then the guest* columns say who ordered
    customerId BIGINT UNSIGNED NULL,
    guestEmail VARCHAR(254) NULL,
    guestFirstName VARCHAR(100) NULL,
    guestLastName VARCHAR(100) NULL,
    -- Random token from a guest's checkout form, so a double click (or two tabs) can't place the same guest order twice
    checkoutToken CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ordreStatus VARCHAR(32) NOT NULL,
    ordredAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    addressLine VARCHAR(255) NOT NULL,
    addressPostalCode VARCHAR(20) NOT NULL,
    addressCity VARCHAR(100) NOT NULL,
    discountCodeId BIGINT UNSIGNED NULL,
    -- kr. taken off by the discount code when ordered, kept even if the code is deleted later
    discountAmount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    shippingPrice DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    shippingWeight DECIMAL(10,3) NOT NULL DEFAULT 0.000,
    PRIMARY KEY (ordreID),
    UNIQUE KEY uq_VeneficiaOrdre_checkoutToken (checkoutToken),
    KEY ix_VeneficiaOrdre_ordreStatus (ordreStatus),
    KEY ix_VeneficiaOrdre_guestEmail (guestEmail),
    CONSTRAINT fk_VeneficiaOrdre_customer
        FOREIGN KEY (customerId) REFERENCES VeneficiaCustomers (VeneficiaCustomerId)
        ON DELETE RESTRICT,
    CONSTRAINT fk_VeneficiaOrdre_discountCode
        FOREIGN KEY (discountCodeId) REFERENCES VeneficiaDiscountCodes (discountCodeID)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaWarehouseLog (
    logId BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    itemVariantId BIGINT UNSIGNED NOT NULL,
    employeeId BIGINT UNSIGNED NULL,
    supplierId BIGINT UNSIGNED NULL,
    ordreId BIGINT UNSIGNED NULL,
    changeType VARCHAR(50) NOT NULL,
    quantityChange INT NOT NULL,
    note TEXT NULL,
    loggedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (logId),
    CONSTRAINT fk_VeneficiaWarehouseLog_itemVariant
        FOREIGN KEY (itemVariantId) REFERENCES VeneficiaItemVariants (itemVariantId)
        ON DELETE RESTRICT,
    CONSTRAINT fk_VeneficiaWarehouseLog_employee
        FOREIGN KEY (employeeId) REFERENCES VeneficiaEmployees (employeeID)
        ON DELETE SET NULL,
    CONSTRAINT fk_VeneficiaWarehouseLog_supplier
        FOREIGN KEY (supplierId) REFERENCES VeneficiaSuppliers (supplierId)
        ON DELETE SET NULL,
    CONSTRAINT fk_VeneficiaWarehouseLog_ordre
        FOREIGN KEY (ordreId) REFERENCES VeneficiaOrdre (ordreID)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaWishlistItems (
    customerId BIGINT UNSIGNED NOT NULL,
    itemVariantId BIGINT UNSIGNED NOT NULL,
    itemAddedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    quantity INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (customerId, itemVariantId),
    CONSTRAINT fk_VeneficiaWishlistItems_customer
        FOREIGN KEY (customerId) REFERENCES VeneficiaCustomers (VeneficiaCustomerId)
        ON DELETE CASCADE,
    CONSTRAINT fk_VeneficiaWishlistItems_itemVariant
        FOREIGN KEY (itemVariantId) REFERENCES VeneficiaItemVariants (itemVariantId)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaReviews (
    customerId BIGINT UNSIGNED NOT NULL,
    itemVariantId BIGINT UNSIGNED NOT NULL,
    ordreId BIGINT UNSIGNED NULL,
    reviewScore TINYINT UNSIGNED NOT NULL,
    reviewedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customerId, itemVariantId),
    CONSTRAINT fk_VeneficiaReviews_customer
        FOREIGN KEY (customerId) REFERENCES VeneficiaCustomers (VeneficiaCustomerId)
        ON DELETE CASCADE,
    CONSTRAINT fk_VeneficiaReviews_itemVariant
        FOREIGN KEY (itemVariantId) REFERENCES VeneficiaItemVariants (itemVariantId)
        ON DELETE CASCADE,
    CONSTRAINT fk_VeneficiaReviews_ordre
        FOREIGN KEY (ordreId) REFERENCES VeneficiaOrdre (ordreID)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaBasketItems (
    customerId BIGINT UNSIGNED NOT NULL,
    itemVariantId BIGINT UNSIGNED NOT NULL,
    amount INT UNSIGNED NOT NULL DEFAULT 1,
    timeAdded DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customerId, itemVariantId),
    CONSTRAINT fk_VeneficiaBasketItems_customer
        FOREIGN KEY (customerId) REFERENCES VeneficiaCustomers (VeneficiaCustomerId)
        ON DELETE CASCADE,
    CONSTRAINT fk_VeneficiaBasketItems_itemVariant
        FOREIGN KEY (itemVariantId) REFERENCES VeneficiaItemVariants (itemVariantId)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaSessions (
    sessionID VARCHAR(128) NOT NULL,
    customerId BIGINT UNSIGNED NULL,
    employeeId BIGINT UNSIGNED NULL,
    sessionData MEDIUMBLOB NOT NULL,
    createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lastActivityAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ValidUntil DATETIME NOT NULL,
    ipAddress VARCHAR(45) NULL,
    userAgent VARCHAR(255) NULL,
    PRIMARY KEY (sessionID),
    KEY ix_VeneficiaSessions_ValidUntil (ValidUntil),
    CONSTRAINT fk_VeneficiaSessions_customer
        FOREIGN KEY (customerId) REFERENCES VeneficiaCustomers (VeneficiaCustomerId)
        ON DELETE CASCADE,
    CONSTRAINT fk_VeneficiaSessions_employee
        FOREIGN KEY (employeeId) REFERENCES VeneficiaEmployees (employeeID)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Failed logins and discount code tries (see src/assets/php/rateLimit.php). limitKey is a sha256 hash, so no email or
-- IP is stored in the clear. Rows older than a day are deleted.
CREATE TABLE IF NOT EXISTS VeneficiaRateLimits (
    limitKey CHAR(64) NOT NULL,
    hitAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_VeneficiaRateLimits_limitKey_hitAt (limitKey, hitAt),
    KEY ix_VeneficiaRateLimits_hitAt (hitAt)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin;

CREATE TABLE IF NOT EXISTS VeneficiaOrdreReturns (
    returnId BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ordreId BIGINT UNSIGNED NOT NULL,
    itemVariantId BIGINT UNSIGNED NOT NULL,
    amount INT UNSIGNED NOT NULL,
    returnReason TEXT NOT NULL,
    returnStatus VARCHAR(32) NOT NULL,
    refundAmount DECIMAL(10,2) NULL,
    requestedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processedAt DATETIME NULL,
    PRIMARY KEY (returnId),
    CONSTRAINT fk_VeneficiaOrdreReturns_ordre
        FOREIGN KEY (ordreId) REFERENCES VeneficiaOrdre (ordreID)
        ON DELETE CASCADE,
    CONSTRAINT fk_VeneficiaOrdreReturns_itemVariant
        FOREIGN KEY (itemVariantId) REFERENCES VeneficiaItemVariants (itemVariantId)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaOrdreItems (
    ordreId BIGINT UNSIGNED NOT NULL,
    itemVariantId BIGINT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    itemPrice DECIMAL(10,2) NOT NULL,
    PRIMARY KEY (ordreId, itemVariantId),
    CONSTRAINT fk_VeneficiaOrdreItems_ordre
        FOREIGN KEY (ordreId) REFERENCES VeneficiaOrdre (ordreID)
        ON DELETE CASCADE,
    CONSTRAINT fk_VeneficiaOrdreItems_itemVariant
        FOREIGN KEY (itemVariantId) REFERENCES VeneficiaItemVariants (itemVariantId)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS VeneficiaItemAttachments (
    itemId BIGINT UNSIGNED NOT NULL,
    attachmentId BIGINT UNSIGNED NOT NULL,
    sortOrder INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (itemId, attachmentId),
    CONSTRAINT fk_VeneficiaItemAttachments_item
        FOREIGN KEY (itemId) REFERENCES VeneficiaItems (itemId)
        ON DELETE CASCADE,
    CONSTRAINT fk_VeneficiaItemAttachments_attachment
        FOREIGN KEY (attachmentId) REFERENCES VeneficiaAttachments (attachmentId)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- danish_ci: tags differing only in case are the same tag, but æ, ø and å stay separate letters (unicode_ci treats å as a)
CREATE TABLE IF NOT EXISTS VeneficiaTags (
    tagId BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tagName VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_danish_ci NOT NULL,
    PRIMARY KEY (tagId),
    UNIQUE KEY uq_VeneficiaTags_tagName (tagName)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tagId first in the key, so finding every item with a tag is a single index range
CREATE TABLE IF NOT EXISTS VeneficiaItemTags (
    tagId BIGINT UNSIGNED NOT NULL,
    itemId BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (tagId, itemId),
    KEY ix_VeneficiaItemTags_itemId (itemId),
    CONSTRAINT fk_VeneficiaItemTags_tag
        FOREIGN KEY (tagId) REFERENCES VeneficiaTags (tagId)
        ON DELETE CASCADE,
    CONSTRAINT fk_VeneficiaItemTags_item
        FOREIGN KEY (itemId) REFERENCES VeneficiaItems (itemId)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
