# Slet varer i kataloget

Admin-siden **Varer** (`/admin/items`) kan slette varer i flere trin, så intet forsvinder ved et uheld.

## Sådan virker det

1. **Vælg og bekræft.** Sæt flueben ved en eller flere varer (eller "Vælg alle"). Knappen viser antallet, fx
   "Slet varer (3)", og er slået fra, indtil der er valgt noget. Knappen åbner en dialog med antallet, navnene (fx
   *Midnight stone – blå guldsten*) og **Annuller**. Ved **flere end 5 varer** skal antallet skrives, før "Slet varer"
   virker. Serveren tjekker det også, så det ikke kan springes over.
2. **Blød sletning.** En slettet vare får `deletedAt` (og `deletedBy`) i `VeneficiaItems`. Den forsvinder fra butikken:
   produktlisten, forsiden, søgning, produktsiden (404), kurven, kassen, sitemaps og admin-overblikkets tal. Alle dens
   rækker (varianter, billeder, tags, kurvlinjer) bliver liggende.
3. **Slettede varer.** Chippen "Slettede varer (N)" over listen fører til `/admin/items?vis=slettede`. Her ses for hver
   vare: hvornår og af hvem den blev slettet, **filstatus** (antal billeder, og om filerne stadig ligger på serveren),
   statussen "Skjult" og knapperne **Gendan** og **Slet permanent**.
4. **Fortryd og gendan.** Efter en sletning vises en toast med **Fortryd**. Den lukker sig selv efter 10 sekunder,
   men ikke mens musen eller fokus er i den. Listen over slettede varer har Gendan pr. række, **Gendan valgte** og
   **Gendan alle**. Gendan sætter `deletedAt` tilbage til `NULL` på den samme række. Der laves aldrig en kopi, så der
   kan ikke opstå dubletter, og at gendanne to gange gør ingenting.
5. **Slet permanent** (efter et "Er du sikker?") sletter varen med varianter, tags, rabatkoder til varen, kurv- og
   ønskeliste-linjer, lagerjusteringer og de billeder, som kun den bruger (både rækker og filer). En vare, der er med i
   en **ordre eller en returnering**, kan ikke slettes permanent, da ordrerne skal beholde deres linjer. Den bliver
   skjult, og knappen er erstattet af en forklaring.

## Sikkerhed og dobbeltklik

- Alle handlinger er POST med CSRF-token og kræver, at man er logget ind som medarbejder.
- Alle id'er valideres som positive heltal (højst 500 pr. handling) og bruges kun i prepared statements.
- Opdateringerne rører kun varer, der stadig er i den tilstand, siden viste (`WHERE deletedAt IS NULL` / `IS NOT NULL`).
  Derfor gør et dobbeltklik eller en genindsendt formular ingenting to gange, og efter hver handling sendes man videre
  (POST → redirect → GET).
- `site.js` låser en formular, mens den sendes. `confirm.js` lytter nu i capture-fasen, så et "Annuller" i et
  `confirm()` ikke efterlader formularen låst.
- Navne indsættes i dialogen med `textContent` og i HTML med `htmlspecialchars`. Filer slettes kun, hvis stien matcher
  vores egne upload-navne (`/uploads/items/<hex>.<ext>`), og først efter commit.
- Alt virker uden JavaScript: så viser serveren bekræftelsesdialogen som et trin for sig, og de valgte rækker
  beholder deres flueben.

## Database

Kør migrationen `database/migrations/26-12-18 - Added soft delete to items.sql` på den eksisterende database. Den
tilføjer `deletedAt`, `deletedBy` (fremmednøgle til medarbejderen, `ON DELETE SET NULL`) og et indeks på `deletedAt`.
`database/schema.sql` har det fulde skema.

## Filoversigt

| Fil | Ændring |
|---|---|
| `database/schema.sql` | `deletedAt`, `deletedBy`, indeks og fremmednøgle på `VeneficiaItems` |
| `database/migrations/26-12-18 - Added soft delete to items.sql` | `ALTER TABLE` til en eksisterende database (ikke i git) |
| `src/admin/items.php` | Flueben, "Slet varer", bekræftelsesdialog, toast med Fortryd, listen over slettede varer, Gendan, Slet permanent |
| `src/admin/item.php` | Banner på en slettet vare, med link til listen over slettede varer |
| `src/admin/index.php` | Overblikkets tal (varer og udsolgte) tæller ikke slettede varer med |
| `src/admin/discountCodes.php` | Slettede varer kan ikke vælges til nye produktrabatter |
| `src/assets/js/adminItems.js` | Ny: "Vælg alle", antal på knapperne, den modale dialog, toasten |
| `src/assets/js/confirm.js` | `data-confirm` på knappen, og lytter i capture-fasen |
| `src/assets/php/products.php` | `loadProductCards()` viser aldrig slettede varer (liste, forside, søgning, relaterede, tom kurv) |
| `src/assets/php/basket.php` | Kurven og kurv-tælleren springer slettede varer over, og de kan ikke lægges i kurven |
| `src/basket.php`, `src/checkout.php`, `src/product.php` | Slettede varer kan ikke lægges i kurv, bestilles eller vises |
| `src/assets/php/sitemapProducts.php`, `src/sitemapCategories.php` | Slettede varer er ikke i sitemaps (opdateres ved slet/gendan) |
| `src/assets/css/mainStyle.css` | `.button--danger`, `.button--danger-outlined`, `.dialog` (flyttet fra `styleguide.css`) og `.toast` |
| `src/assets/css/admin.css` | `.items-*`, `.delete-dialog__list`, `.status--hidden` |
| `src/assets/css/styleguide.css`, `src/styleguide.html` | De nye komponenter på `/styleguide` |
| `design-system/veneficia/MASTER.md` | Knapper, Dialog, Slet varer, Toast og statussen Skjult |

## Testcases

Kør migrationen først, og log ind som medarbejder.

| # | Trin | Forventet |
|---|---|---|
| 1 | Åbn `/admin/items` uden at vælge noget | "Slet varer" er slået fra |
| 2 | Vælg 2 varer, klik "Slet varer" | Dialogen viser "Slet 2 varer?" og begge navne. Intet felt til antal |
| 3 | Klik Annuller (eller tryk Esc) i dialogen | Dialogen lukker, intet er slettet, fluebenene er der stadig |
| 4 | Bekræft sletningen af de 2 varer | Varerne forsvinder fra listen. Toasten siger "2 varer slettet: …", og chippen viser "Slettede varer (2)" |
| 5 | Klik "Fortryd" i toasten | Begge varer er tilbage i listen med samme ID. Toasten siger "2 varer gendannet" |
| 6 | Vælg 6 varer, klik "Slet varer" | Dialogen beder om antallet. "Slet varer" er slået fra, indtil der står 6 |
| 7 | Send formularen med et forkert antal (fx med JS slået fra) | Fejlen "Skriv antallet af varer (6) …", dialogen vises igen, intet er slettet |
| 8 | Dobbeltklik på "Slet varer" i dialogen | Varerne slettes én gang, og der kommer én toast |
| 9 | Send den samme sletning igen fra en anden fane | Toasten siger "Varerne var allerede slettet." Intet ændres |
| 10 | Åbn en slettet vares URL i butikken | 404. Varen er heller ikke i `/products`, i søgeforslag, på forsiden eller i `/sitemap-products.xml` |
| 11 | En kunde har en slettet vare i kurven | Den vises ikke i kurven, tælles ikke med (logget ind) og kommer ikke med i ordren. Efter Gendan er den der igen |
| 12 | Åbn "Slettede varer" | Tidspunkt, hvem der slettede, filstatus ("2 billeder, i orden" / "1 af 2 mangler" / "Ingen billeder") og statussen "Skjult" |
| 13 | Klik "Gendan" på en række, og klik igen fra en gammel fane | Varen er tilbage én gang. Andet klik: "Varerne var allerede gendannet." Ingen dublet |
| 14 | Vælg flere, og klik "Gendan valgte". Derefter "Gendan alle" (bekræft) | De valgte og derefter resten kommer tilbage. Tælleren bliver 0 |
| 15 | "Slet permanent" på en vare, der aldrig er bestilt. Annuller først, bekræft derefter | Annuller: intet sker, og de andre knapper virker straks. Bekræft: rækken og dens billedfiler i `uploads/items` er væk |
| 16 | En vare, der er i en ordre, i listen over slettede varer | Ingen "Slet permanent", men "I ordrer, kan ikke slettes permanent". Ordren viser stadig varen |
| 17 | Send en POST uden eller med forkert `csrfToken` | "Siden var udløbet. Prøv igen." Intet ændres |
| 18 | Send `ids[]=abc`, `ids[]=-1` eller `ids[][]=1` | Ignoreres ("Vælg de varer, der skal slettes.") |
| 19 | En vare hedder `<img src=x onerror=alert(1)>` | Navnet vises som tekst i listen, dialogen, toasten og `confirm()`. Intet script kører |
| 20 | Åbn `/admin/items` logget ud | Man sendes til `/admin/login` |
| 21 | Hele flowet med JavaScript slået fra | Bekræftelsen vises som et trin fra serveren, Annuller er et link tilbage, og toasten bliver stående |
| 22 | Åbn en slettet vare i admin (`/admin/item?id=…`) | Banneret "Varen er slettet og vises ikke i butikken" med link til listen |
