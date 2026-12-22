import { createContext, useContext, useEffect, useState, type ReactNode } from 'react';
import { apiRequest, clearToken, getToken, setToken as persistToken } from '../api/client';
import type { UnitInfo } from '../types';

type AuthContextValue = {
  unit: UnitInfo | null;
  isLoggedIn: boolean;
  ready: boolean;
  login: (token: string, unit: UnitInfo) => Promise<void>;
  logout: () => Promise<void>;
};

const AuthContext = createContext<AuthContextValue | undefined>(undefined);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [unit, setUnit] = useState<UnitInfo | null>(null);
  const [ready, setReady] = useState(false);

  useEffect(() => {
    (async () => {
      const token = await getToken();

      if (!token) {
        setReady(true);
        return;
      }

      try {
        const data = await apiRequest<{ unit: UnitInfo }>('/yo');
        setUnit(data.unit);
      } catch {
        await clearToken();
      } finally {
        setReady(true);
      }
    })();
  }, []);

  const login = async (token: string, loggedInUnit: UnitInfo) => {
    await persistToken(token);
    setUnit(loggedInUnit);
  };

  const logout = async () => {
    await clearToken();
    setUnit(null);
  };

  return (
    <AuthContext.Provider value={{ unit, isLoggedIn: unit !== null, ready, login, logout }}>
      {children}
    </AuthContext.Provider>
  );
}

export function useAuth(): AuthContextValue {
  const context = useContext(AuthContext);

  if (!context) {
    throw new Error('useAuth debe usarse dentro de AuthProvider');
  }

  return context;
}
