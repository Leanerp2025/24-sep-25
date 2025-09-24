# UWC PHP Video App

This project is ready to be uploaded to GitHub.

## How to Use

1. **Sensitive Data**: All secrets, passwords, and tokens should be stored in a `.env` file or in your database. The `.gitignore` ensures these are not committed.
2. **Uploads**: The `uploads_secure/` directory is ignored by git and will not be uploaded.
3. **Dependencies**: If you use Composer or npm, add your `composer.json` or `package.json` before pushing.
4. **Database**: The schema is managed via SQL files or migrations. Do not commit your actual database files.
5. **Azure Credentials**: Are stored in the database (`azure_settings` table) and not in code or config files.

## First Time Setup

- Run `composer install` if you use Composer.
- Copy `.env.example` to `.env` and fill in your local secrets (optional, not present by default).
- Import your SQL schema into MySQL (`uwc` database).

## What is ignored by git

- All credentials, secrets, and tokens
- Uploads and user files
- IDE and OS artifacts
- Local dependency directories

## How to Upload to GitHub

1. Initialize git (if not already):
   ```sh
   git init
   ```
2. Add all files:
   ```sh
   git add .
   ```
3. Commit:
   ```sh
   git commit -m "Initial commit"
   ```
4. Create a new repo on GitHub and follow their instructions to push your code.

---

**Do not commit any credentials, secrets, or user-uploaded files!**
