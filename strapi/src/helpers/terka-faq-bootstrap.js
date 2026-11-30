'use strict';

const UID = 'api::terka-faq.terka-faq';

// Czech labels and hints shown in the admin edit form. Strapi keeps these in the DB
// (content-manager configuration), not in schema.json, so they are set here once.
// Only empty descriptions are filled: what an admin changes in "Configure the view" stays.
const FIELD_HINTS = {
  Otazka: {
    label: 'Otázka',
    description: 'Otázka tak, jak by ji položil občan, např. „Kolik stojí poplatek za psa?“. Slouží jen AI asistentce Terce, na webu se nezobrazuje.',
  },
  Odpoved: {
    label: 'Odpověď',
    description: 'Ověřená, úplná odpověď úřadu (částky, termíny, místo, kontakt). Terka ji použije přednostně a cituje ji.',
  },
  Klicova_slova: {
    label: 'Klíčová slova',
    description: 'Nepovinné. Synonyma a jiné formulace dotazu, např. „pes, psí známka, poplatek ze psa“.',
  },
  Kategorie: {
    label: 'Kategorie',
    description: 'Nepovinné. Jen pro přehled v administraci.',
  },
  Platnost_do: {
    label: 'Platnost do',
    description: 'Nepovinné. Po tomto dni Terka odpověď přestane používat (např. ceník platný do konce roku).',
  },
  Zdroj_url: {
    label: 'Odkaz na zdroj',
    description: 'Nepovinné. Stránka nebo dokument na webu, na který Terka u odpovědi odkáže, např. /obecni-urad/poplatky nebo celá adresa https://… Bez odkazu vede citace na úvodní stránku webu.',
  },
};

async function applyFieldHints(strapi) {
  const contentTypes = strapi.plugin('content-manager').service('content-types');
  const contentType = contentTypes.findContentType(UID);
  if (!contentType) {
    return;
  }

  const configuration = await contentTypes.findConfiguration(contentType);
  const metadatas = { ...(configuration.metadatas || {}) };
  let changed = false;

  for (const [field, hint] of Object.entries(FIELD_HINTS)) {
    const current = metadatas[field];
    if (!current || !current.edit || current.edit.description) {
      continue;
    }

    metadatas[field] = {
      ...current,
      edit: { ...current.edit, label: hint.label, description: hint.description },
      list: { ...(current.list || {}), label: hint.label },
    };
    changed = true;
  }

  if (changed) {
    const { uid, ...rest } = configuration;
    await contentTypes.updateConfiguration(contentType, { ...rest, metadatas });
  }
}

/**
 * The frontend reads Strapi with a "custom" API token whose permissions live in the DB.
 * Give every custom content-API token that can already read aktuality (= the frontend
 * token) read access to the FAQ, so the AI ingest works right after deploy.
 * Full-access / read-only tokens already see every content type.
 */
async function grantFrontendTokenRead(strapi) {
  const tokens = await strapi.db.query('admin::api-token').findMany({
    where: { type: 'custom' },
    populate: ['permissions'],
  });

  for (const token of tokens) {
    if (token.kind && token.kind !== 'content-api') {
      continue;
    }

    const actions = new Set((token.permissions || []).map((permission) => permission.action));
    if (!actions.has('api::aktuality.aktuality.find')) {
      continue;
    }

    for (const action of [`${UID}.find`, `${UID}.findOne`]) {
      if (actions.has(action)) {
        continue;
      }

      await strapi.db.query('admin::api-token-permission').create({
        data: { action, token: token.id },
      });
      strapi.log.info(`[terka-faq] granted ${action} to API token "${token.name}"`);
    }
  }
}

module.exports = async function terkaFaqBootstrap(strapi) {
  // Never block the boot: both steps are conveniences with a manual fallback
  for (const step of [applyFieldHints, grantFrontendTokenRead]) {
    try {
      await step(strapi);
    } catch (error) {
      strapi.log.warn(`[terka-faq] bootstrap step ${step.name} failed: ${error.message}`);
    }
  }
};
