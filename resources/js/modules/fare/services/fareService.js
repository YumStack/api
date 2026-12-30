import { httpClient } from '@/services/api';

export const fareService = {
  async listAdmin() {
    const { data } = await httpClient.get('/fares');
    return data;
  },
  async create(payload) {
    const { data } = await httpClient.post('/fares', payload);
    return data.data;
  },
  async update(category, payload) {
    const { data } = await httpClient.patch(`/fares/${encodeURIComponent(category)}`, payload);
    return data.data;
  },
  async remove(category) {
    const { data } = await httpClient.delete(`/fares/${encodeURIComponent(category)}`);
    return data;
  },
  async estimate(payload) {
    const { data } = await httpClient.post('/public/fares/estimate', payload);
    return data.data;
  },
};
