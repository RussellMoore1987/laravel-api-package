CREATE DATABASE IF NOT EXISTS `core_api_testing`;
GRANT ALL PRIVILEGES ON `core_api_testing`.* TO 'core_api'@'%';
GRANT ALL PRIVILEGES ON `core_api_dev`.* TO 'core_api'@'%';
FLUSH PRIVILEGES;
