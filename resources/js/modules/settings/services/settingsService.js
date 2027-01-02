import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api';
import { mockAuditLogs, mockRoles } from '@/services/mockDatabase';

const rolesState = structuredClone(mockRoles);
const auditLogsState = structuredClone(mockAuditLogs);

export const settingsService = {
  async listRoles() {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/roles');
      return data.data;
    }
    return structuredClone(rolesState);
  },

  async togglePermission(roleKey, module, action) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch(`/roles/${roleKey}/permissions`, { module, action });
      return data;
    }
    const idx = rolesState.findIndex((r) => r.key === roleKey);
    if (idx === -1) throw { status: 404, message: 'Role not found' };
    const current = rolesState[idx].permissions[module] || [];
    if (current.includes(action)) {
      rolesState[idx].permissions[module] = current.filter((a) => a !== action);
    } else {
      rolesState[idx].permissions[module] = [...current, action];
    }
    return structuredClone(rolesState[idx]);
  },

  async createRole(payload) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post('/roles', payload);
      return data;
    }
    const key = (payload.key || payload.name || 'role')
      .toLowerCase()
      .trim()
      .replace(/[^a-z0-9]+/g, '_')
      .replace(/^_+|_+$/g, '') || `role_${Date.now()}`;
    if (rolesState.some((r) => r.key === key)) throw { status: 422, message: 'Role key already exists' };
    const role = {
      key,
      name: payload.name,
      description: payload.description || '',
      isSystem: false,
      defaultRoute: payload.defaultRoute || '/admin',
      permissions: structuredClone(payload.permissions || {}),
    };
    rolesState.push(role);
    return structuredClone(role);
  },

  async updateRole(roleKey, payload) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch(`/roles/${roleKey}`, payload);
      return data;
    }
    const idx = rolesState.findIndex((r) => r.key === roleKey);
    if (idx === -1) throw { status: 404, message: 'Role not found' };
    rolesState[idx] = { ...rolesState[idx], ...payload };
    return structuredClone(rolesState[idx]);
  },

  async deleteRole(roleKey) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.delete(`/roles/${roleKey}`);
      return data;
    }
    const idx = rolesState.findIndex((r) => r.key === roleKey);
    if (idx === -1) throw { status: 404, message: 'Role not found' };
    rolesState.splice(idx, 1);
    return { deleted: true, key: roleKey };
  },

  async listUsers() {
    const { data } = await httpClient.get('/users');
    return data.data || [];
  },

  async createUser(payload) {
    const { data } = await httpClient.post('/users', payload);
    return data;
  },

  async updateUser(id, payload) {
    const { data } = await httpClient.patch(`/users/${id}`, payload);
    return data;
  },

  async uploadCompanyLogo(companyId, file) {
    const formData = new FormData();
    formData.append('logo', file);
    const { data } = await httpClient.post(`/companies/${companyId}/logo`, formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
    return data;
  },

  async listAuditLogs(companyId, isSuperAdmin = false) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/audit-logs');
      return data.data;
    }
    if (isSuperAdmin) return structuredClone(auditLogsState);
    return structuredClone(auditLogsState.filter((l) => l.companyId === companyId));
  },

  recordAudit(entry) {
    auditLogsState.unshift({
      ...entry,
      id: `aud_${Date.now()}`,
      ipAddress: '196.188.14.90',
      createdAt: new Date().toISOString(),
    });
  },

  async getDriverMapSettings() {
    const { data } = await httpClient.get('/settings/driver-map');
    return data;
  },

  async updateDriverMapSettings(payload) {
    const { data } = await httpClient.put('/settings/driver-map', payload);
    return data;
  },

  async getMapSecuritySettings() {
    const { data } = await httpClient.get('/settings/map-security');
    return data;
  },

  async updateMapSecuritySettings(payload) {
    const { data } = await httpClient.put('/settings/map-security', payload);
    return data;
  },

  async getMapSecurityStats(hours = 24) {
    const { data } = await httpClient.get('/settings/map-security/stats', { params: { hours } });
    return data;
  },

  async revokeMapSubject(subject) {
    const { data } = await httpClient.post('/settings/map-security/revoke', { subject });
    return data;
  },

  async restoreMapSubject(subject) {
    const { data } = await httpClient.post('/settings/map-security/restore', { subject });
    return data;
  },

  async rotateMapTokenEpoch() {
    const { data } = await httpClient.post('/settings/map-security/rotate-epoch');
    return data;
  },

  async getAppUpdateSettings() {
    const { data } = await httpClient.get('/settings/app-update');
    return data.android || data;
  },

  async updateAppUpdateSettings(payload) {
    const { data } = await httpClient.put('/settings/app-update', payload);
    return data.android || data;
  },

  async getSuperAdminAccount() {
    const { data } = await httpClient.get('/settings/superadmin-account');
    return data;
  },

  async updateSuperAdminAccount(payload) {
    const { data } = await httpClient.put('/settings/superadmin-account', payload);
    return data;
  },

};
