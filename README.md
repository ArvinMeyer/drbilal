# Medical Pricing System - Deployment Guide

A comprehensive web-based medical pricing and billing system with customer management, receipt generation, and provider sub-category support.

## 🚀 Features

- **User Authentication**: Secure login with JWT tokens
- **Customer Management**: Complete CRUD operations with medical information
- **Medical Tests & Categories**: Organized test categories with pricing
- **Insurance Providers**: Support for provider sub-categories and degrees
- **Receipt System**: Generate, manage, and track receipts
- **History & Reports**: Complete receipt history with filtering and search
- **Responsive Design**: Works on desktop, tablet, and mobile devices

## 📋 Requirements

- **Web Server**: Apache or Nginx
- **PHP**: Version 7.4 or higher
- **MySQL**: Version 5.7 or higher (or MariaDB 10.2+)
- **Extensions**: PDO, PDO_MySQL, JSON, OpenSSL

## 🛠️ Installation Steps

### 1. Upload Files to Your Domain

Upload all files to your web hosting directory (usually `public_html` or `www`):

```
your-domain.com/
├── Medical_Pricing_System.html
├── config/
│   └── database.php
├── api/
│   ├── auth.php
│   ├── customers.php
│   ├── medical-data.php
│   ├── receipts.php
│   └── password-reset.php
├── database.sql
├── logs/ (will be created automatically)
└── uploads/ (will be created automatically)
```

### 2. Create MySQL Database

1. **Access your hosting control panel** (cPanel, Plesk, etc.)
2. **Create a new MySQL database**:
   - Database name: `medical_pricing_system` (or your preferred name)
   - Create a database user with full privileges
3. **Import the database schema**:
   - Use phpMyAdmin or MySQL command line
   - Import the `database.sql` file

### 3. Configure Database Connection

Edit `config/database.php` and update these settings:

```php
// Database Configuration
define('DB_HOST', 'localhost');        // Your database host
define('DB_NAME', 'your_db_name');     // Your database name
define('DB_USER', 'your_db_user');     // Your database username
define('DB_PASS', 'your_db_password'); // Your database password

// Security Configuration - IMPORTANT!
define('JWT_SECRET', 'your-super-secret-jwt-key-change-this-immediately');

// Production Settings
define('DEBUG_MODE', false);  // Set to false for production
```

### 4. Set File Permissions

Set proper permissions for directories:

```bash
chmod 755 config/
chmod 755 api/
chmod 777 logs/
chmod 777 uploads/
```

### 5. Test the Installation

1. **Access your domain**: `https://your-domain.com/Medical_Pricing_System.html`
2. **Default login credentials**:
   - Username: `admin`
   - Password: `admin123`
3. **Change the default password immediately** after first login

## ⚙️ Configuration Options

### Security Settings

In `config/database.php`:

```php
// JWT token expiration (in seconds)
define('SESSION_LIFETIME', 3600); // 1 hour

// Login attempt limits
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_TIME', 900); // 15 minutes

// Enable/disable CORS for API access
define('ENABLE_CORS', true);
define('ALLOWED_ORIGINS', ['https://your-domain.com']);
```

### System Settings

Access the backend settings to configure:

- **Exchange Rate**: USD to LBP conversion rate
- **Company Information**: Name, address, phone for receipts
- **Receipt Numbering**: Prefix and format

## 🔒 Security Best Practices

### 1. Change Default Credentials
```sql
-- Update admin password (use a strong password)
UPDATE users SET password = '$2y$10$your_hashed_password' WHERE username = 'admin';
```

### 2. Secure JWT Secret
- Generate a random 64-character string for `JWT_SECRET`
- Never share this key publicly

### 3. Database Security
- Use a strong database password
- Limit database user privileges
- Regular database backups

### 4. File Security
- Set appropriate file permissions
- Protect config files from direct access
- Regular security updates

## 📊 Database Schema

The system uses the following main tables:

- **users**: User accounts and authentication
- **customers**: Customer information and medical data
- **categories**: Test and insurance categories
- **medical_tests**: Available medical tests
- **insurance_providers**: Insurance companies
- **provider_subcategories**: Sub-categories for providers
- **subcategory_degrees**: Degree levels within subcategories
- **test_prices**: Pricing matrix for tests
- **receipts**: Receipt headers
- **receipt_items**: Receipt line items
- **system_settings**: Application configuration
- **audit_logs**: Activity logging

## 🔧 API Endpoints

### Authentication
- `POST /api/auth.php?action=login` - User login
- `POST /api/auth.php?action=logout` - User logout
- `GET /api/auth.php?action=verify` - Verify token
- `GET /api/auth.php?action=profile` - Get user profile

### Customers
- `GET /api/customers.php` - Get all customers
- `GET /api/customers.php?id=1` - Get specific customer
- `POST /api/customers.php` - Create customer
- `PUT /api/customers.php?id=1` - Update customer
- `DELETE /api/customers.php?id=1` - Delete customer

### Medical Data
- `GET /api/medical-data.php?action=all-data` - Get all medical data
- `GET /api/medical-data.php?action=categories` - Get categories
- `GET /api/medical-data.php?action=tests` - Get medical tests
- `GET /api/medical-data.php?action=providers` - Get providers
- `POST /api/medical-data.php?action=pricing` - Update pricing

### Receipts
- `GET /api/receipts.php` - Get all receipts
- `GET /api/receipts.php?id=1` - Get specific receipt
- `POST /api/receipts.php` - Create receipt
- `PUT /api/receipts.php?id=1` - Update receipt
- `DELETE /api/receipts.php?id=1` - Delete receipt

## 🐛 Troubleshooting

### Common Issues

**1. Database Connection Error**
- Check database credentials in `config/database.php`
- Ensure database server is running
- Verify user privileges

**2. 500 Internal Server Error**
- Check PHP error logs
- Verify file permissions
- Enable `DEBUG_MODE` temporarily for detailed errors

**3. Login Issues**
- Check if database tables were created properly
- Verify JWT_SECRET is set
- Check browser console for JavaScript errors

**4. API Not Working**
- Ensure mod_rewrite is enabled (Apache)
- Check CORS settings if accessing from different domain
- Verify PHP extensions are installed

### Debug Mode

For development, enable debug mode in `config/database.php`:

```php
define('DEBUG_MODE', true);
```

This will show detailed error messages. **Never enable in production.**

## 📱 Browser Compatibility

- Chrome 70+
- Firefox 65+
- Safari 12+
- Edge 79+
- Mobile browsers (iOS Safari, Chrome Mobile)

## 🔄 Updates and Maintenance

### Regular Maintenance
1. **Database Backups**: Schedule regular backups
2. **Log Rotation**: Clean old log files periodically
3. **Security Updates**: Keep PHP and MySQL updated
4. **Monitor Disk Space**: Especially logs and uploads directories

### Updating the System
1. Backup your database and files
2. Upload new files
3. Run any database migrations if provided
4. Test thoroughly before going live

## 📞 Support

For technical support or customization requests, please contact your development team.

## 📄 License

This software is proprietary. All rights reserved.

---

**Important**: Always test the system in a staging environment before deploying to production. Keep regular backups of your database and files. 