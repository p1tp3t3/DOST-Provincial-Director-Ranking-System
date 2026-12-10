// How the Activity Logs page shows an entry's action type and the person's
// role. The types are what ActivityLogHelper writes ('log in', 'log out',
// 'create', ...).

export const ACTIVITY_TYPES = [
    { value: 'log in',   label: 'Log in',   color: 'success', icon: 'mdi-login' },
    { value: 'log out',  label: 'Log out',  color: 'grey',    icon: 'mdi-logout' },
    { value: 'create',   label: 'Create',   color: 'indigo',  icon: 'mdi-plus-circle-outline' },
    { value: 'update',   label: 'Update',   color: 'blue',    icon: 'mdi-pencil-outline' },
    { value: 'delete',   label: 'Delete',   color: 'error',   icon: 'mdi-trash-can-outline' },
    { value: 'generate', label: 'Generate', color: 'teal',    icon: 'mdi-account-multiple-plus-outline' },
    { value: 'export',   label: 'Export',   color: 'purple',  icon: 'mdi-export' },
    { value: 'view',     label: 'View',     color: 'orange',  icon: 'mdi-eye-outline' },
];

// Entries written before the types were renamed used 'login' / 'logout'.
const ALIASES = { login: 'log in', logout: 'log out' };

const typeOf = (type) => ACTIVITY_TYPES.find(t => t.value === (ALIASES[type] ?? type));

export const typeLabel = (type) => typeOf(type)?.label ?? (type ? type.charAt(0).toUpperCase() + type.slice(1) : '-');
export const typeColor = (type) => typeOf(type)?.color ?? 'grey';
export const typeIcon  = (type) => typeOf(type)?.icon ?? 'mdi-circle-outline';
export const sameType  = (a, b) => (ALIASES[a] ?? a) === (ALIASES[b] ?? b);

const ROLES = {
    super_admin:          { label: 'Super Admin',          short: 'Super Admin', color: 'indigo' },
    sub_admin:            { label: 'Sub Admin',            short: 'Sub Admin',   color: 'purple' },
    regional_director:    { label: 'Regional Director',    short: 'Reg. Director', color: 'deep-purple' },
    provincial_admin:     { label: 'Provincial Admin',     short: 'Prov. Admin', color: 'teal' },
    provincial_director:  { label: 'Provincial Director',  short: 'Director',    color: 'blue' },
    employee:             { label: 'Employee',             short: 'Employee',    color: 'grey' },
};

const humanize = (role) => role ? role.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase()) : '-';

export const roleLabel = (role) => ROLES[role]?.label ?? humanize(role);
export const roleShort = (role) => ROLES[role]?.short ?? humanize(role);
export const roleColor = (role) => ROLES[role]?.color ?? 'grey';
