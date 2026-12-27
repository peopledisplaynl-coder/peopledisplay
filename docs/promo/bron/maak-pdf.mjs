// Maakt de PDF's in docs/promo. Nodig: npm install + npx playwright-core install chromium. Starten: node docs/promo/bron/maak-pdf.mjs
import { chromium } from 'playwright-core';
import { fileURLToPath, pathToFileURL } from 'node:url';
const bron = fileURLToPath(new URL('./', import.meta.url)), uit = fileURLToPath(new URL('../', import.meta.url));
const b = await chromium.launch(process.env.CHROME ? { executablePath: process.env.CHROME } : {});
for (const [van, naar] of [['presentatie', 'PeopleDisplay_Presentatie'], ['folder', 'PeopleDisplay_Folder'], ['poster', 'PeopleDisplay_Poster_in_en_uitchecken'], ['poster-andere-locatie', 'PeopleDisplay_Poster_andere_locatie'], ['medewerkers', 'PeopleDisplay_Handleiding_medewerkers'], ['mobiel', 'PeopleDisplay_Handleiding_mobiele_app']]) {
  const p = await b.newPage({ viewport: { width: 794, height: 1123 }, deviceScaleFactor: 2.5 });
  await p.goto(pathToFileURL(`${bron}${van}.html`).href, { waitUntil: 'networkidle' });
  await p.evaluate(() => document.fonts.ready);
  const over = await p.evaluate(() => [...document.querySelectorAll('.p,.pg,body,section')].filter((e) => e.scrollHeight > e.clientHeight + 2 && e.clientHeight).map((e) => `${e.className}: ${e.scrollHeight - e.clientHeight}px te lang`));
  await p.pdf({ path: `${uit}${naar}.pdf`, preferCSSPageSize: true, printBackground: true });
  console.log(naar, over.join(' | '));
}
await b.close();
