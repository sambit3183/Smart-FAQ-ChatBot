-- Smart FAQ Chatbot with Human Ticket Handoff
-- Re-runnable schema for MySQL 8.0+ / MariaDB 10.4+ (InnoDB, utf8mb4, UTC)

CREATE DATABASE IF NOT EXISTS `faq_chatbot`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `faq_chatbot`;

-- ---------------------------------------------------------------------------
-- 1. FAQs (Knowledge base with FULLTEXT index on question and answer)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `faqs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `question` VARCHAR(255) NOT NULL,
    `answer` TEXT NOT NULL,
    `category` VARCHAR(80) NOT NULL DEFAULT 'General',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    FULLTEXT KEY `ft_faqs_qa` (`question`, `answer`),
    KEY `idx_faqs_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. Conversations (Stores SHA-256 hash of session_token, never raw token)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `conversations` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_token` CHAR(64) NOT NULL,
    `status` ENUM('bot', 'waiting', 'with_agent', 'closed') NOT NULL DEFAULT 'bot',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_conversations_session_token` (`session_token`),
    KEY `idx_conversations_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. Messages
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `messages` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `conversation_id` INT UNSIGNED NOT NULL,
    `sender` ENUM('user', 'bot', 'agent') NOT NULL,
    `body` TEXT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_messages_conversation_id` (`conversation_id`, `id`),
    CONSTRAINT `fk_messages_conversation`
        FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. Agents
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `agents` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `email` VARCHAR(190) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_agents_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. Tickets
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tickets` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `conversation_id` INT UNSIGNED NOT NULL,
    `customer_name` VARCHAR(100) NOT NULL,
    `email` VARCHAR(190) NOT NULL,
    `status` ENUM('open', 'in_progress', 'resolved') NOT NULL DEFAULT 'open',
    `assigned_agent_id` INT UNSIGNED NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tickets_conversation_id` (`conversation_id`),
    KEY `idx_tickets_status_created` (`status`, `created_at`),
    KEY `idx_tickets_assigned_agent` (`assigned_agent_id`),
    CONSTRAINT `fk_tickets_conversation`
        FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_tickets_assigned_agent`
        FOREIGN KEY (`assigned_agent_id`) REFERENCES `agents` (`id`)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 6. Rate Limits
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `rate_limits` (
    `bucket` VARCHAR(120) NOT NULL,
    `hits` INT UNSIGNED NOT NULL DEFAULT 1,
    `window_start` DATETIME NOT NULL,
    PRIMARY KEY (`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Seed Data: 10 Generic Support FAQs (idempotent via INSERT IGNORE)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `faqs` (`id`, `question`, `answer`, `category`) VALUES
(
    1,
    'How long does shipping take?',
    'Standard shipping takes 3 to 5 business days within the continental US. Express shipping arrives in 1 to 2 business days, and international orders typically take 7 to 14 business days.',
    'Shipping'
),
(
    2,
    'What is your return policy?',
    'You can return unused items in their original packaging within 30 days of delivery. Visit our returns portal with your order number to generate a prepaid return label.',
    'Returns'
),
(
    3,
    'How do refunds work and when will I receive mine?',
    'Once we receive and inspect your returned item, refunds are processed within 3 to 5 business days back to your original payment method. Bank posting times may add 2 to 3 business days.',
    'Refunds'
),
(
    4,
    'How do I reset my password?',
    'Click "Forgot Password" on the sign-in screen and enter your account email address. We will send a password reset link that stays active for 30 minutes.',
    'Account'
),
(
    5,
    'What payment methods do you accept?',
    'We accept Visa, Mastercard, American Express, Discover, PayPal, Apple Pay, and bank transfers for annual enterprise invoices.',
    'Billing'
),
(
    6,
    'How can I track my order?',
    'After your order ships, we email you a tracking link. You can also view live shipping updates anytime in your account under Orders > Order History.',
    'Shipping'
),
(
    7,
    'What are your customer support hours?',
    'Our automated FAQ assistant is available 24/7. Live support agents are online Monday through Friday from 9:00 AM to 6:00 PM UTC.',
    'Support'
),
(
    8,
    'How do I delete my account?',
    'Go to Account Settings > Privacy and select "Delete Account". After email verification, your profile and personal data are permanently removed within 7 days.',
    'Account'
),
(
    9,
    'What are your pricing plans?',
    'We offer a Free Starter plan, a Pro plan at $19 per month, and custom Team pricing. Annual billing includes a 20% discount on all paid tiers.',
    'Pricing'
),
(
    10,
    'How can I contact customer support?',
    'You can ask questions right here in the chat widget, request a human agent to open a support ticket, or email our team at support@example.com.',
    'Support'
);

-- ---------------------------------------------------------------------------
-- Seed Data: Default Support Agent (bcrypt hash only)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `agents` (`id`, `name`, `email`, `password_hash`) VALUES
(
    1,
    'Support Admin',
    'admin@example.com',
    '$2y$10$DFvGGy7x27P.pYNmBGPaM.JTDGPj9tMseLhnUKEZFxk7LY63RMR0S'
);
