# Google sign-in: setting up Google Cloud (G0)

These are the steps that only the owner can do, because they need his Google account. Nothing of Google sign-in shows in
any shop until the keys file in step 5 is on the server. The plan is radiance-pos-apps `docs/GOOGLE-SIGNIN.md` (9959a92),
and the code is `core/Google.php` and `core/GoogleLinks.php`.

## 1. Before you start

- radianceph.com is verified in [Google Search Console](https://search.google.com/search-console) under your
  @radianceph.com account. Google's brand check needs this.
- https://radianceph.com/privacy says that Radiance POS keeps a person's Google account ID and email to sign them in,
  and nothing else. Google reads this page.
- You have an @radianceph.com email for support, for example support@radianceph.com.
- You have the R mark as a square PNG, 120 × 120 px.

## 2. The project

1. Open https://console.cloud.google.com and sign in with your @radianceph.com account.
2. At the top, click the project picker, then **New project**.
3. Set **Project name** to `Radiance Sign-in` and **Organization** to `radianceph.com`. Click **Create**.
4. Add a second owner, so the company never depends on one account: go to **IAM & Admin → IAM → Grant access**, enter
   another @radianceph.com admin, set **Role** to **Owner**, and click **Save**.

## 3. The consent screen (Google Auth Platform)

1. Make sure the `Radiance Sign-in` project is selected. Go to **APIs & Services → OAuth consent screen**, then
   **Get started**.
2. **App information:**
   - App name: `Radiance`.
   - User support email: your @radianceph.com support email.
3. **Audience:** **External**.
4. **Contact information:** your @radianceph.com email. Accept the policy and click **Create**.
5. **Branding:**
   - App logo: the R mark PNG.
   - App home page: `https://radianceph.com`.
   - Privacy policy: `https://radianceph.com/privacy`.
   - Authorized domains: `radianceph.com`.
   - Click **Save**.
6. **Data access:** add only these three non-sensitive scopes, then click **Save**. With only these, Google does no
   security review.
   - `openid`
   - `.../auth/userinfo.email`
   - `.../auth/userinfo.profile`
7. **Audience:** click **Publish app**. While it is in Testing, Google blocks everyone who isn't on the test list.
8. **Verification center:** submit the brand for verification. Google shows the name "Radiance" and the logo only
   after it approves, and that can take a few days. Sign-in still works before then; the screen just shows the domain.

## 4. The POS web client

1. Go to **Google Auth Platform → Clients → Create client**.
2. **Application type:** **Web application**. **Name:** `POS web`.
3. **Authorized redirect URIs:** add exactly `https://posv3.radianceph.com/oauth/google`.
   - It is the same for every shop: the shop rides in the round's `state`.
   - Use no slash at the end and no other path.
4. Leave **Authorized JavaScript origins** empty.
5. Click **Create**, then **Download JSON**, or copy the **Client ID** and **Client secret**.

Later phases add their own clients here. Don't make them yet:
- **POS Android:** an Android client for `com.radianceph.posv3` with the release key's SHA-1.
- **POS Windows:** a Desktop app client.
- **The Academy:** a web client with the redirect `https://academy.radianceph.com/auth/google/callback`.

## 5. The keys file on the server

The file goes on the Hostinger account at `~/radiance-pos/run/keys/google-oauth.json`. That folder is beside the access
keys file, outside every shop and every release. Its permission is `0600`. Its exact shape:

```json
{
  "web": {
    "client_id": "123456789012-abc123def456.apps.googleusercontent.com",
    "client_secret": "GOCSPX-..."
  },
  "android": { "client_ids": [], "debug_client_ids": [] },
  "desktop": null,
  "redirect_uri": "https://posv3.radianceph.com/oauth/google"
}
```

- Only `web` is required, with both of its values. Without it, nothing shows.
- `android` and `desktop` are for the apps' phases (W2). Leave them empty for now.
- `redirect_uri` is optional. Without it, each shop uses its own host followed by `/oauth/google`.
- The secret never goes into git, a chat, an issue or a log. It is put on the server in a step you approve in a dialog,
  or you put it there yourself.

## 6. The site root's redirect page

Google returns to `https://posv3.radianceph.com/oauth/google`. That address is the page `public_html/oauth/google/index.php`.

- `deploy/site.sh` installs it from `deploy/site/oauth-google.php`.
- That script runs only when a release goes live on the shops' `current` line.
- To try it on the demo line (/test) first, the page has to be installed once by running `deploy/site.sh` with the canary
  release's folder. That is a change to the host, so it is asked for in a dialog.

## 7. Turning it on

- Once the keys file is there, every shop takes Google sign-in (your answer: on at release).
- **Always off on the demo.**
- Radiance support turns it off for a single shop in **Settings → Integrations → Google sign-in**. The shop's own people
  can see the switch but can't change it.
- To try it on /test before any other shop, have Radiance support turn it off on the other shops first, then put the
  keys file in.

## 8. A first check on /test

1. Sign in with your password. In **Profile**, tick **This is my own device**.
2. Type your password under **Google** and click **Link Google**. Choose your account.
3. Sign out. The sign-in page now shows **Sign in with Google**. Use it.
4. Office → Employees → you: the Google line shows your email masked, `ma•••@gmail.com`.
