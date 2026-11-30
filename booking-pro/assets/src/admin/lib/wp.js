const el = window.wp.element;

export const {
  useState,
  useEffect,
  useLayoutEffect,
  useMemo,
  useRef,
  useCallback,
  useReducer,
  useContext,
  createContext,
  createPortal,
  render,
  createRoot,
} = el;

export const BKP = window.BKP;
export const can = (cap) => !!(BKP.caps && BKP.caps[cap]);
