# Email digest: images from the server — design (#3269)

## Intent

The HTML digest carries every article image and feed icon inside the mail, so it is large and opens slowly. Lars wants a
setting to load the images from the app server instead, with the pros and cons of both explained where it is chosen.

## Decided by Lars

- A setting per account: images in the email or from the server.
- The server stores the images. It keeps them for 90 days.
- They are stored in a Symfony cache pool.
- The settings page describes both choices; the texts are below.
- The Email digest page has a public address used only for these images (added 2026-12-26, during the build).
- Entering that address runs a check whether it will work (added 2026-12-26, during the build).

## Non-goals

- Any change to the text format, or to which articles and images a digest holds.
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

## The image address

A text field directly under "Images", shown only for HTML with "From the server". It is stored per account like every
setting on this page, and only the image links use it: article links keep the public base URL. So the reader can stay on
Tailscale while only the images are reachable from the internet. Empty means the public base URL, which the empty field
shows as its placeholder; a wrong one such as `http://localhost:3333` is visible there.

It takes a full `http` or `https` address of at most 255 characters, with a path if the app runs in one but no query, fragment
or login, and saves when the field is left. Anything else shows the error and is not saved.

| | Label | Description | Error |
|---|---|---|---|
| en | Image address | The address your mail app loads images from. It must be reachable from the internet. Leave empty to use the one shown. | Enter a full address, for example https://reader.example.com. |
| de | Adresse für Bilder | Die Adresse, von der deine Mail-App die Bilder lädt. Sie muss aus dem Internet erreichbar sein. Leer lassen, um die angezeigte zu verwenden. | Gib eine vollständige Adresse ein, zum Beispiel https://reader.example.com. |
| fr | Adresse des images | L'adresse depuis laquelle votre application de messagerie charge les images. Elle doit être accessible depuis Internet. Laissez vide pour utiliser celle affichée. | Saisissez une adresse complète, par exemple https://reader.example.com. |
| es | Dirección de las imágenes | La dirección desde la que tu aplicación de correo carga las imágenes. Debe ser accesible desde internet. Déjala vacía para usar la que se muestra. | Introduce una dirección completa, por ejemplo https://reader.example.com. |

**The check.** It runs when a new address is saved and when "From the server" is chosen, so an empty field checks the
address it shows. The server stores a one-off test picture and downloads it through the address, over the guarded client
every outbound fetch uses. That is the way a mail service takes. The result stands under the field and never blocks saving:

- The guard refuses private, loopback and Tailscale addresses, and names public DNS does not know, which is exactly "not
  reachable from the internet".
- The test picture is different every time, so another install of this app cannot pass for this one.
- A server that cannot reach its own public address through its router gets "no answer" although mail services may reach
  it. The text therefore points to the test email.

| | en | de | fr | es |
|---|---|---|---|---|
| running | Checking the address… | Adresse wird geprüft … | Vérification de l'adresse… | Comprobando la dirección… |
| works | The address works: images load from it. | Die Adresse funktioniert: Bilder werden von dort geladen. | L'adresse fonctionne : les images se chargent depuis celle-ci. | La dirección funciona: las imágenes se cargan desde ella. |
| not public | This address does not seem to be reachable from the internet. If it is spelled correctly, images will be missing in Gmail and often elsewhere. | Diese Adresse scheint nicht aus dem Internet erreichbar zu sein. Falls sie richtig geschrieben ist, fehlen die Bilder in Gmail und oft auch in anderen Apps. | Cette adresse ne semble pas accessible depuis Internet. Si elle est bien écrite, les images manqueront dans Gmail et souvent ailleurs. | Parece que esta dirección no es accesible desde internet. Si está bien escrita, faltarán las imágenes en Gmail y a menudo en otras aplicaciones. |
| no answer | The server could not connect to this address. Its port or certificate may be wrong. Send a test email to be sure. | Der Server konnte keine Verbindung zu dieser Adresse aufbauen. Vielleicht stimmt der Port oder das Zertifikat nicht. Sende zur Sicherheit eine Test-E-Mail. | Le serveur n'a pas pu se connecter à cette adresse. Le port ou le certificat est peut-être incorrect. Envoyez un e-mail de test pour en être sûr. | El servidor no ha podido conectarse a esta dirección. Puede que el puerto o el certificado no sean correctos. Envía un correo de prueba para asegurarte. |
| wrong answer | Something answers at this address, but it is not this reader. | Unter dieser Adresse antwortet etwas, aber nicht dieser Reader. | Quelque chose répond à cette adresse, mais ce n'est pas ce lecteur. | Algo responde en esta dirección, pero no es este lector. |
| not checked | The address could not be checked. Try again later. | Die Adresse konnte nicht geprüft werden. Versuche es später erneut. | L'adresse n'a pas pu être vérifiée. Réessayez plus tard. | No se pudo comprobar la dirección. Inténtalo más tarde. |
| button beside a warning | Check again | Erneut prüfen | Vérifier à nouveau | Comprobar de nuevo |

## How it works

**Sending.** The images are downloaded and shrunk as today. For "from the server" each result is stored, and the mail links
to it below the account's image address. An image that cannot be downloaded or stored is left out, as
today.

**Storage.** One new filesystem pool with a lifetime of 90 days. An image is stored under a name made from its content (128
bits of a SHA-256, base64url), so the same picture is stored once for all users, and storing it again renews its 90 days.

**Serving.** `GET /api/digest-images/{name}` answers the image, or a `404` problem once it is gone. It is public: a mail app
has no token, and the name cannot be guessed. The response is cacheable by anyone and carries the image proxy's
`nosniff` and `Content-Security-Policy` headers.

**Clean-up.** A daily planned task prunes the pool, by the worker and by Strato's tick. It runs even when no digest is on, so
images also go after the last user switches the digest off.

**API.** The digest settings in `/api/me` and `PATCH /api/me/digest` gain `imageDelivery`: `embedded` or `linked`. Required in
the `PATCH`, like the other fields. A migration adds the column with the default `embedded`, on both engines.
The image address adds `imageBaseUrl` (a string or null, also required in the `PATCH`) and the read-only
`imageBaseUrlDefault`, with a nullable column of its own. `POST /api/me/digest/image-check` with `{"imageBaseUrl": …}` answers `{"result": …}`.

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
