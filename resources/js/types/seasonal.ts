export type SeasonId = 'christmas';

/** Active seasonal decorations, as resolved by the store-settings bootstrap (null when off). */
export interface SeasonalThemeConfig {
    season: SeasonId;
    snow: boolean;
    greeting: boolean;
}
