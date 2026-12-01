# Connecting the CMS with SIAKAD

The CMS (`admin.ppdutragung.my.id`) and SIAKAD (`siamad.madutragung.my.id`) call each other over HTTPS with two shared values. Until both sides have them, the CMS only simulates sending questions and SIAKAD's calls are refused.

| What | In the CMS | In SIAKAD's `.env` |
|---|---|---|
| Where the CMS calls SIAKAD | SIAKAD address `https://siamad.madutragung.my.id/api/cms` | — |
| Where SIAKAD calls the CMS | — (shown on the CMS page) | `CMS_WEBHOOK_URL=https://admin.ppdutragung.my.id/api/webhooks/siakad` |
| API key (CMS → SIAKAD) | API key | `SIAKAD_API_KEY=` the same value |
| Shared secret (signs calls both ways) | Shared secret | `CMS_WEBHOOK_SECRET=` the same value |

## Steps

1. **CMS:** sign in as superadmin, open **SIAKAD → Integrasi SIAKAD**.
2. Enter the SIAKAD address. Click **Generate** next to *API key* and next to *Shared secret* (or enter the values SIAKAD already has).
3. **Before saving**, copy both values into SIAKAD's `.env` on the SIAKAD server, together with the `CMS_WEBHOOK_URL` line shown on the page:
   ```bash
   CMS_WEBHOOK_URL=https://admin.ppdutragung.my.id/api/webhooks/siakad
   CMS_WEBHOOK_SECRET=<shared secret>
   SIAKAD_API_KEY=<API key>
   ```
   then on the SIAKAD server: `php artisan config:cache`.
4. **CMS:** switch on **Connect to SIAKAD**, choose the site that receives articles (Ma'had Aly), and **Save**. The key and secret are stored encrypted and are not shown again.
5. Click **Test connection** in the CMS. Expected: *Connected*. Then **Test connection** in SIAKAD (Integrasi CMS). Expected: *Connected*.
6. The page's checks must all be green. In particular **Queue worker**: questions to SIAKAD and article pictures are sent in the background, so Horizon must run (`deploy/horizon.conf`, see `docs/deployment.md` 3.5).

## If the test fails

| Message | Fix |
|---|---|
| refused the API key (401) | The API key differs from SIAKAD's `SIAKAD_API_KEY`. |
| refused the signature (401) | The shared secret differs from SIAKAD's `CMS_WEBHOOK_SECRET`, or a server clock is off by more than 5 minutes (`timedatectl`). |
| not set up there (403) | SIAKAD's `.env` lacks `CMS_WEBHOOK_SECRET` or `SIAKAD_API_KEY`, or `config:cache` was not run. |
| Not found (404) | The SIAKAD address is wrong: it must end with `/api/cms`. |
| could not be reached | DNS, HTTPS certificate or firewall between the servers. |

Every call in both directions is listed under **SIAKAD → Integration log**. Values in the CMS `.env` (`SIAKAD_DRIVER`, `SIAKAD_BASE_URL`, …) still work, but anything saved on the page takes precedence.
