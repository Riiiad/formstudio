export interface CountryOption {
  label: string;
  value: string;
}

/**
 * Curated ISO 3166-1 alpha-2 country list used by the Country Select palette element.
 * Stored as standard editable options on the node so editors can reorder priority countries
 * or localize labels directly in the Builder without external runtime dependencies.
 */
export const COUNTRY_OPTIONS: CountryOption[] = [
  { label: 'Germany', value: 'DE' },
  { label: 'Austria', value: 'AT' },
  { label: 'Switzerland', value: 'CH' },
  { label: 'France', value: 'FR' },
  { label: 'United Kingdom', value: 'GB' },
  { label: 'United States', value: 'US' },
  { label: 'Belgium', value: 'BE' },
  { label: 'Netherlands', value: 'NL' },
  { label: 'Luxembourg', value: 'LU' },
  { label: 'Italy', value: 'IT' },
  { label: 'Spain', value: 'ES' },
  { label: 'Portugal', value: 'PT' },
  { label: 'Poland', value: 'PL' },
  { label: 'Czechia', value: 'CZ' },
  { label: 'Denmark', value: 'DK' },
  { label: 'Sweden', value: 'SE' },
  { label: 'Norway', value: 'NO' },
  { label: 'Finland', value: 'FI' },
  { label: 'Ireland', value: 'IE' },
  { label: 'Canada', value: 'CA' },
  { label: 'Australia', value: 'AU' },
  { label: 'Japan', value: 'JP' },
  { label: 'Other', value: 'OTHER' },
];
