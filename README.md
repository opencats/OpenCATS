# OpenCATS
[![Codacy Badge](https://api.codacy.com/project/badge/Grade/948d67033d624e9382a332af20339c00)](https://www.codacy.com/app/OpenCATS/OpenCATS?utm_source=github.com&amp;utm_medium=referral&amp;utm_content=opencats/OpenCATS&amp;utm_campaign=Badge_Grade)
[![CI/CD Pipeline](https://github.com/opencats/OpenCATS/actions/workflows/ci.yml/badge.svg)](https://github.com/opencats/OpenCATS/actions/workflows/ci.yml)

OpenCATS is a Free and Open Source Candidate/Applicant Tracking System designed for Recruiters to manage recruiting process from job posting, candidate application, through to candidate selection and submission.

## Contributing

Contributions to OpenCATS are very welcome.

If you're looking for something useful to work on, see the
[OpenCATS Modernisation & Contributor Roadmap](https://github.com/orgs/opencats/projects/2).

The roadmap includes work ranging from small PHP 8.4/8.5 and code-quality fixes,
through database and UI improvements, to larger recruitment, search, API and
integration features.

Please see [CONTRIBUTING.md](CONTRIBUTING.md) before starting substantial work.

More details: 

<http://www.opencats.org>

End user/Installation  documentation:

<https://documentation.opencats.org>

OpenCATS YouTube channel:

<https://www.youtube.com/channel/UChJ_YF1w74o8iWFAYa9w0xQ>

Support Forums:

<http://forums.opencats.org>

Issues:

[Open Issues](https://github.com/opencats/OpenCATS/issues?q=is%3Aopen)

## Attachment storage on custom web servers

Deny all direct HTTP access to the `attachments/` and `upload/` directories,
including aliases and paths under a subdirectory installation. On Apache, make
sure the supplied `.htaccess` rules are active or enforce the same denial in
the virtual host. On Nginx, apply the deny rule ahead of static-file and PHP
locations. [Bundled Nginx configuration](docker/nginx-opencats.conf)

Remove any direct-access exception for backup progress. The application serves
authorised downloads and backup progress through PHP. Live progress requires
PHP to handle a poll while the backup request is running.
