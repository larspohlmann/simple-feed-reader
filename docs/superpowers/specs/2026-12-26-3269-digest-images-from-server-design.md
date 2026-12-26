# Email digest: images from the server — design (#3269)

## Intent

The HTML digest carries every article image and feed icon inside the mail, so it is large and opens slowly. Lars wants a
setting to load the images from the app server instead, with the pros and cons of both explained where it is chosen.

## Decided by Lars

- A setting per account: images in the email or from the server.
- The server stores the images. It keeps them for 90 days.
- They are stored in a Symfony cache pool.
- The settings page describes both choices; the texts are below.

## Non-goals

- Any change to the text format, or to which articles and images a digest holds.
- Checking whether the server can be reached from outside.
- Recording who opened a mail.

## The setting

A row "Images" directly under "Format", shown only while the format is HTML. It saves like the other digest settings, and
the test mail follows it. "In the email" is the default, so nobody's digest changes. Switching to plain text keeps the
choice.

The explanation stands in its own untitled group below all the controls of the page, a definition list as on the Offline
page, and is hidden with the row.

| | Row | Choice 1 | Choice 2 |
|---|---|---|---|
| en | Images | In the email | From the server |
| de | Bilder | In der E-Mail | Vom Server |
| fr | Images | Dans l'e-mail | Depuis le serveur |
| es | Imágenes | En el correo | Desde el servidor |

**In the email**

- en: Images always show, even offline. The email is larger and opens more slowly.
- de: Bilder werden immer angezeigt, auch offline. Die E-Mail ist größer und öffnet langsamer.
- fr: Les images s'affichent toujours, même hors ligne. L'e-mail est plus lourd et s'ouvre plus lentement.
- es: Las imágenes se ven siempre, incluso sin conexión. El correo pesa más y se abre más despacio.

**From the server**

- en: The email is small and opens faster. Images only show if your mail app can reach this server. If it is only on
  Tailscale or your home network, they often stay missing, in Gmail always. Some mail apps ask before loading them. After
  90 days they disappear from old emails.
- de: Die E-Mail ist klein und öffnet schneller. Bilder erscheinen nur, wenn deine Mail-App diesen Server erreicht. Ist er
  nur über Tailscale oder im Heimnetz erreichbar, fehlen sie oft, in Gmail immer. Manche Mail-Apps fragen vor dem Laden
  nach. Nach 90 Tagen verschwinden sie aus alten E-Mails.
- fr: L'e-mail est léger et s'ouvre plus vite. Les images ne s'affichent que si votre application de messagerie peut
  joindre ce serveur. S'il n'est accessible que par Tailscale ou votre réseau domestique, elles manquent souvent, et
  toujours dans Gmail. Certaines applications demandent avant de les charger. Après 90 jours, elles disparaissent des
  anciens e-mails.
- es: El correo pesa poco y se abre más rápido. Las imágenes solo se ven si tu aplicación de correo puede acceder a este
  servidor. Si solo es accesible por Tailscale o tu red doméstica, a menudo faltan, y en Gmail siempre. Algunas
  aplicaciones preguntan antes de cargarlas. A los 90 días desaparecen de los correos antiguos.

Gmail always, because Google's servers fetch the images, not the phone.

## How it works

**Sending.** The images are downloaded and shrunk as today. For "from the server" each result is stored, and the mail links
to it below the public base URL every mail link uses. An image that cannot be downloaded or stored is left out, as
today.

**Storage.** One new filesystem pool with a lifetime of 90 days. An image is stored under a name made from its content (128
bits of a SHA-256, base64url), so the same picture is stored once for all users, and storing it again renews its 90 days.

**Serving.** `GET /api/digest-images/{name}` answers the image, or a `404` problem once it is gone. It is public: a mail app
has no token, and the name cannot be guessed. The response is cacheable by anyone and carries the image proxy's
`nosniff` and `Content-Security-Policy` headers.

**Clean-up.** A daily planned task prunes the pool, by the worker and by Strato's tick. It runs even when no digest is on, so
images also go after the last user switches the digest off.

**API.** The digest settings in `/api/me` and `PATCH /api/me/digest` gain `imageDelivery`: `embedded` or `linked`. Required in
the `PATCH`, like the other fields. One migration adds the column with the default `embedded`, on both engines.

My calls:

- The small logo in the header stays inside the mail in both cases, so the header is always whole.
- No rate limit on the image endpoint: Gmail fetches for many people from shared addresses, and an answer only reads one
  small file.
- The clean-up is separate from the hourly social one: it opens every stored file, too much per hour on Strato's network
  storage.
- **Gmail cuts a mail at about 102 KB** of HTML, and links are longer than embedded references. The fullest mail of #3263
  was 99 KB. The builder measures the same mail with links and saves markup if it crosses the line; the 60 articles stay.
- I estimate 40 MB per user for 90 days of full daily digests.

## Approaches

- **Cache pool (picked by Lars).** Expiry is built in, staged social images already live in one, and it survives updates on
  Docker and Strato. Each image goes through PHP, and clearing the pool by hand empties old mails.
- **Plain files served by the web server.** Slightly faster per image, but needs its own clean-up and its own setup for
  Docker, Strato and the dev stack.
- **Fetching the original when the mail is opened.** Dropped: slow on first open, and images vanish with their source.

## iOS client

The setting is plain JSON behind the bearer token. The image endpoint deliberately has no login and answers an image, as
only mail apps call it; a native client could load it unchanged.

## Left to the builder

Names, file split and tests. The tests cover both choices in the mail, an image that cannot be stored, a stored and an
expired image over HTTP without a login, one picture shared by two digests, the clean-up on both drivers, and the row and
explanation appearing only for HTML. `docs/features.md` follows.

## Framework check

**Installed:** using a `symfony/cache` filesystem pool for storage and expiry, its `PruneableInterface` for the clean-up,
Scheduler for the daily run, and Mailer/Mime for the embedded images as today. `UriSigner` does not fit because the
name itself cannot be guessed and a signature only makes the link longer.
**Not installed:** LiipImagineBundle and Flysystem do not fit because the images are already shrunk and one pool stores
them.
