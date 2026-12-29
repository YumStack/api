import { httpClient } from '@/services/api';

const BASE = '/employers';

export const employerService = {
  async list(params = {}) {
    const { data } = await httpClient.get(BASE, { params });
    return { items: data.data ?? [], meta: data.meta ?? { total: 0, page: 1, lastPage: 1, perPage: 20 } };
  },
  async stats() {
    const { data } = await httpClient.get(`${BASE}/stats`);
    return data.data ?? {};
  },
  async create(payload) {
    const { data } = await httpClient.post(BASE, payload);
    return data.data;
  },
  async update(id, payload) {
    const { data } = await httpClient.patch(`${BASE}/${id}`, payload);
    return data.data;
  },
  async remove(id) {
    await httpClient.delete(`${BASE}/${id}`);
  },
  async departments(employerId) {
    const { data } = await httpClient.get(`${BASE}/${employerId}/departments`);
    return data.data ?? [];
  },
  async createDepartment(employerId, payload) {
    const { data } = await httpClient.post(`${BASE}/${employerId}/departments`, payload);
    return data.data;
  },
  async updateDepartment(employerId, departmentId, payload) {
    const { data } = await httpClient.patch(`${BASE}/${employerId}/departments/${departmentId}`, payload);
    return data.data;
  },
  async removeDepartment(employerId, departmentId) {
    await httpClient.delete(`${BASE}/${employerId}/departments/${departmentId}`);
  },
  async employees(employerId, params = {}) {
    const { data } = await httpClient.get(`${BASE}/${employerId}/employees`, { params });
    return { items: data.data ?? [], meta: data.meta ?? { total: 0, page: 1, lastPage: 1, perPage: 50 } };
  },
  async createEmployee(employerId, payload) {
    const { data } = await httpClient.post(`${BASE}/${employerId}/employees`, payload);
    return data.data;
  },
  async updateEmployee(employerId, employeeId, payload) {
    const { data } = await httpClient.patch(`${BASE}/${employerId}/employees/${employeeId}`, payload);
    return data.data;
  },
  async removeEmployee(employerId, employeeId) {
    await httpClient.delete(`${BASE}/${employerId}/employees/${employeeId}`);
  },
  async auditLogs(params = {}) {
    const { data } = await httpClient.get(`${BASE}/audit-logs`, { params });
    return { items: data.data ?? [], meta: data.meta ?? { total: 0, page: 1, lastPage: 1, perPage: 30 } };
  },
};
